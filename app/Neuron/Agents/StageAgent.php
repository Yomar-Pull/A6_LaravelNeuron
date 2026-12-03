<?php

namespace App\Neuron\Agents;

use App\Models\Agent as CatalogAgent;
use App\Models\ExecutionStage;
use App\Neuron\Exceptions\MissingAiKey;
use App\Neuron\Exceptions\StageError;
use App\Neuron\Providers\AiProviders;
use App\Neuron\Tools\ListFilesTool;
use App\Neuron\Tools\ReadFileTool;
use App\Neuron\Tools\SearchFilesTool;
use App\Neuron\Tools\StageCommandTool;
use App\Neuron\Tools\StageNotCompletedTool;
use App\Plans\PlanCatalog;
use App\Plans\PlanInterruptions;
use NeuronAI\Providers\AIProviderInterface;

/**
 * El agente que ejecuta una etapa: un hilo propio por etapa (su id), así varias etapas corren a la vez
 * sin compartir historial. Lo que produjeron sus dependencias le llega en las instrucciones. Llama al
 * modelo con la clave de quien pidió el plan, lee el repositorio de la etapa y ejecuta los comandos que
 * su agente tiene permitidos (StageCommandTool).
 */
final class StageAgent extends BaseAgent
{
    private ExecutionStage $stage;

    private int $userId;

    /** La herramienta de comandos de esta etapa, con la lista de los que su agente puede usar. */
    private StageCommandTool $commands;

    /** Se arman una vez por etapa: llevan lo que respondieron las etapas anteriores. */
    private string $stageInstructions;

    public function __construct(
        AiProviders $aiProviders,
        private readonly PlanCatalog $catalog,
    ) {
        parent::__construct($aiProviders);
        // El resultado se conserva hasta que RunStageJob confirma que lo guardó.
        $this->retainCompletionUntilAcknowledged();
    }

    /**
     * El agente de esa etapa. Se comprueba ya quién pidió el plan y que tenga clave de IA: si no, la
     * etapa no empieza.
     *
     * @throws StageError si quien pidió el plan ya no está activo
     * @throws MissingAiKey
     */
    public function forStage(ExecutionStage $stage): static
    {
        $agent = $this->for($stage->getKey());
        $agent->stage = $stage;
        $agent->userId = self::userOf($stage);
        $agent->commands = StageCommandTool::make($stage, $agent->userId, $this->catalog);
        $agent->stageInstructions = self::instructionsFor($stage, $agent->commands->menu());

        return $agent->setAiProvider($agent->provider());
    }

    protected function provider(): AIProviderInterface
    {
        $planId = $this->stage->plan_id;

        // Si interrumpen el plan, la llamada al modelo se corta y no se prueba otra clave.
        return $this->aiProviders->for($this->userId, fn (): bool => PlanInterruptions::announced($planId));
    }

    protected function instructions(): string
    {
        return $this->stageInstructions;
    }

    protected function tools(): array
    {
        $tools = [
            ReadFileTool::make($this->stage, $this->userId, $this->catalog, ...config('agent.read.file')),
            ListFilesTool::make($this->stage, $this->userId, $this->catalog, ...config('agent.read.list')),
            SearchFilesTool::make($this->stage, $this->userId, $this->catalog, ...config('agent.read.search')),
            StageNotCompletedTool::make(),
        ];

        // Un agente sin comandos no recibe esa herramienta: no tendría ningún valor válido que pedir.
        return $this->commands->menu() === [] ? $tools : [...$tools, $this->commands];
    }

    protected function limits(): array
    {
        return config('agent.limits.stage');
    }

    /**
     * Quien pidió el plan: la etapa llama al modelo con su clave. Se comprueba en cada etapa, como al
     * aprobar el plan (ExecutionPlanTool): un usuario o empresa suspendidos no sigue gastando su clave.
     *
     * @throws StageError
     */
    private static function userOf(ExecutionStage $stage): int
    {
        $user = $stage->plan->conversation?->user;
        if (! $user?->isActive()) {
            throw StageError::inactiveRequester();
        }

        return $user->id;
    }

    /** @param  array<string, string>  $commands  nombre => descripción */
    private static function instructionsFor(ExecutionStage $stage, array $commands): string
    {
        $previous = ExecutionStage::query()
            ->where('plan_id', $stage->plan_id)
            ->whereIn('etapa_id', $stage->depende_de)
            ->orderBy('etapa_id')
            ->get(['etapa_id', 'respuesta'])
            ->map(fn (ExecutionStage $done) => "### {$done->etapa_id}\n\n{$done->respuesta}")
            ->implode("\n\n");

        return strtr((string) file_get_contents(resource_path('orquestador/instrucciones-etapa.md')), [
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
