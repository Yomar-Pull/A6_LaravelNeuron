<?php

namespace App\Services\Agent;

use App\Enums\TenantStatus;
use App\Enums\UserStatus;
use App\Models\Agent as CatalogAgent;
use App\Models\AgentMessage;
use App\Models\AgentRun;
use App\Models\Conversation;
use App\Models\ExecutionPlan;
use App\Models\ExecutionStage;
use App\Models\User;
use App\Services\Agent\Tools\StageCommandTool;
use App\Services\Agent\Tools\StageTool;
use NeuronAI\Agent\Agent;
use NeuronAI\Agent\Nodes\ChatNode;
use NeuronAI\Chat\History\EloquentMessageStore;
use NeuronAI\Exceptions\ToolException;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Workflow\Persistence\EloquentPersistence;
use Throwable;

/**
 * Arma el agente de NeuronAI que ejecuta una etapa: un hilo propio por etapa (su id), así varias
 * etapas corren a la vez sin compartir historial. Lo que produjeron sus dependencias le llega en las
 * instrucciones. Llama al modelo con la clave de quien pidió el plan, y ejecuta los comandos que su
 * agente tiene permitidos (StageCommandTool).
 */
final readonly class StageAgent
{
    public function __construct(
        private AiProviders $providers,
        private string $instructions,
        private int $contextWindow,
        private float $historyTrimRatio,
        private int $leaseSeconds,
        /** @var array{steps: int, rejections: int, unauthorized: int} */
        private array $limits,
        private StageCommandTool $commandTool,
        /** @var list<StageTool> leer_archivo, listar_archivos y buscar_texto */
        private array $readTools,
    ) {}
    public function for(ExecutionStage $stage): Agent
    {
        $userId = $this->userOf($stage);
        $commands = $this->commandTool->for($stage, $userId);
        $agent = Agent::make()
            ->setThreadId($stage->getKey())
            ->setAiProvider($this->providers->for($userId))
            ->setInstructions($this->instructionsFor($stage, $commands->menu()))
            ->setMessageStore(new EloquentMessageStore(AgentMessage::class))
            ->setPersistence(new EloquentPersistence(AgentRun::class))
            ->setContextWindow($this->contextWindow)
            ->setHistoryTrimRatio($this->historyTrimRatio)
            ->setLeaseTimeout($this->leaseSeconds)
            ->retainCompletionUntilAcknowledged()
            ->toolMaxRuns($this->limits['steps'])
            ->addMiddleware(ChatNode::class, new AgentLimits(...$this->limits))
            ->toolErrorHandler(self::toolFailure(...));

        $agent->addTool(array_map(fn (StageTool $tool) => $tool->for($stage, $userId), $this->readTools));

        // Un agente sin comandos no recibe esa herramienta: no tendría ningún valor válido que pedir.
        return $commands->menu() === [] ? $agent : $agent->addTool($commands);
    }
    /**
     * Una herramienta que falla no aborta la etapa: el error vuelve al modelo como resultado de la
     * llamada. Un permiso perdido sí la detiene (RunStageJob la falla sin reintentos).
     */
    private static function toolFailure(Throwable $exception, ToolCall $call): ?ToolOutput
    {
        if ($exception instanceof StagePermissionRevoked) {
            return null;
        }
        if ($exception instanceof ToolException) {
            return ToolOutput::error($exception->getMessage());
        }
        // Un fallo nuestro (un bug, la base caída): el detalle queda en el log y el modelo no lo ve.
        report($exception);

        return ToolOutput::error("La herramienta {$call->getName()} falló por un error interno y no se completó.");
    }
    /**
     * Quien pidió el plan: la etapa llama al modelo con su clave. Se comprueba en cada etapa, como al
     * aprobar el plan (ExecutionPlanTool): un usuario o tenant suspendido no sigue gastando su clave.
     *
     * @throws InactiveRequester
     */
    private function userOf(ExecutionStage $stage): int
    {
        $userId = Conversation::query()
            ->whereIn('id', ExecutionPlan::query()->whereKey($stage->plan_id)->select('conversacion_id'))
            ->value('user_id');
        $active = $userId !== null && User::query()
            ->whereKey($userId)
            ->where('tenant_id', $stage->tenant_id)
            ->where('estado', UserStatus::Active)
            ->whereHas('tenant', fn ($tenant) => $tenant->where('estado', TenantStatus::Active))
            ->exists();
        if (! $active) {
            throw new InactiveRequester;
        }

        return $userId;
    }
    /** @param  array<string, string>  $commands  nombre => descripción */
    private function instructionsFor(ExecutionStage $stage, array $commands): string
    {
        $previous = ExecutionStage::query()
            ->where('plan_id', $stage->plan_id)
            ->whereIn('etapa_id', $stage->depende_de)
            ->orderBy('etapa_id')
            ->get(['etapa_id', 'respuesta'])
            ->map(fn (ExecutionStage $done) => "### {$done->etapa_id}\n\n{$done->respuesta}")
            ->implode("\n\n");

        return strtr($this->instructions, [
            '{agente}' => $stage->agente,
            '{descripcion}' => CatalogAgent::query()->where('slug', $stage->agente)->value('descripcion') ?? 'sin descripción',
            '{repositorio}' => $stage->repositorio,
            '{acceso}' => $stage->acceso === 'leer' ? 'solo leer, sin cambiar nada' : 'leer y escribir',
            '{rutas}' => implode(', ', $stage->rutas),
            '{previas}' => $previous === '' ? 'Esta etapa no depende de otras.' : $previous,
            '{comandos}' => $commands === []
                ? 'Tu agente no tiene comandos: trabaja con lo que recibes.'
                : "Con la herramienta `ejecutar_comando` puedes ejecutar estos comandos en la raíz del repositorio:\n\n"
                    .implode("\n", array_map(fn (string $name, string $description) => "- `{$name}`: {$description}", array_keys($commands), $commands)),
        ]);
    }
}
