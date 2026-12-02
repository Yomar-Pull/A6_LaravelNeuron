<?php

namespace App\Providers;

use App\Models\AiKey;
use App\Services\Agent\AiProviders;
use App\Services\Agent\ConversationAgent;
use App\Services\Agent\ConversationTurn;
use App\Services\Agent\ProviderFactory;
use App\Services\Agent\RequestClassifier;
use App\Services\Agent\StageAgent;
use App\Services\Agent\SummaryAgent;
use App\Services\Agent\Tools\ExecutionPlanTool;
use App\Services\Agent\Tools\ListFilesTool;
use App\Services\Agent\Tools\ReadFileTool;
use App\Services\Agent\Tools\ReadMemoryTool;
use App\Services\Agent\Tools\SaveMemoryTool;
use App\Services\Agent\Tools\SearchFilesTool;
use App\Services\Agent\Tools\SearchMemoryTool;
use App\Services\Agent\Tools\StageCommandTool;
use App\Services\Plans\PlanCatalog;
use App\Services\Plans\PlanExecution;
use App\Services\Plans\PlanProposals;
use App\Services\Plans\PlanRegistry;
use App\Services\Plans\PlanValidator;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use LogicException;
use NeuronAI\Providers\AIProviderInterface;

/**
 * Cómo se construye el agente. Se usa bind (no singleton): cada turno lee la configuración vigente y
 * no comparte estado con otro. El proveedor de IA lleva la clave del usuario del turno o de la etapa.
 * Los tests reemplazan el proveedor por el FakeAIProvider de NeuronAI.
 */
class AgentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Siempre con la clave de un usuario: se pide a través de AiProviders, nunca sin ella.
        $this->app->bind(AIProviderInterface::class, function (Application $app, array $parameters) {
            /** @var AiKey $key */
            $key = $parameters['aiKey'] ?? throw new LogicException('El proveedor de IA se crea con la clave de un usuario: usa AiProviders.');

            $provider = $key->provider ?? throw new LogicException("El proveedor {$key->proveedor} no está en el catálogo.");

            // Una URL guardada antes en una clave que no la necesita no se usa.
            return $app->make(ProviderFactory::class)->make($provider, (string) $key->clave, $provider->needsKeyUrl() ? $key->url : null, $key->modelo);
        });
        $this->app->bind(AiProviders::class, fn (Application $app) => new AiProviders($app));
        $this->app->bind(PlanValidator::class, fn () => new PlanValidator(config('agent.plan_tool')));
        $this->app->bind(ExecutionPlanTool::class, fn (Application $app) => new ExecutionPlanTool(
            definitionPath: config('agent.plan_tool'),
            catalog: $app->make(PlanCatalog::class),
            validator: $app->make(PlanValidator::class),
            registry: $app->make(PlanRegistry::class),
            execution: $app->make(PlanExecution::class),
        ));
        $this->app->bind(ConversationAgent::class, fn (Application $app) => new ConversationAgent(
            providers: $app->make(AiProviders::class),
            instructions: (string) file_get_contents(resource_path('orquestador/instrucciones-planificacion.md')),
            questionInstructions: (string) file_get_contents(resource_path('orquestador/instrucciones-consulta.md')),
            memoryInstructions: (string) file_get_contents(resource_path('orquestador/instrucciones-memoria.md')),
            contextWindow: config('agent.model.context_window'),
            historyTrimRatio: config('agent.model.history_trim_ratio'),
            leaseSeconds: config('agent.lease_seconds'),
            limits: config('agent.limits.chat'),
            planTool: $app->make(ExecutionPlanTool::class),
            memoryTools: [$app->make(SaveMemoryTool::class), $app->make(SearchMemoryTool::class), $app->make(ReadMemoryTool::class)],
        ));
        $this->app->bind(StageCommandTool::class, function (Application $app) {
            $commands = config('agent.commands');
            $longest = max($commands['timeout'], ...array_map(fn (array $command) => $command['timeout'] ?? 0, array_values($commands['allowed'])));
            if ($longest >= config('agent.lease_seconds')) {
                throw new LogicException('Un comando de etapa no puede durar tanto como la reserva de su etapa: baja agent.commands.timeout o sube agent.lease_seconds.');
            }

            return new StageCommandTool(
                catalog: $app->make(PlanCatalog::class),
                commands: $commands['allowed'],
                timeout: $commands['timeout'],
                outputLimit: $commands['output_limit'],
            );
        });
        $this->app->bind(ReadFileTool::class, fn (Application $app) => new ReadFileTool($app->make(PlanCatalog::class), ...config('agent.read.file')));
        $this->app->bind(ListFilesTool::class, fn (Application $app) => new ListFilesTool($app->make(PlanCatalog::class), ...config('agent.read.list')));
        $this->app->bind(SearchFilesTool::class, fn (Application $app) => new SearchFilesTool($app->make(PlanCatalog::class), ...config('agent.read.search')));
        $this->app->bind(StageAgent::class, fn (Application $app) => new StageAgent(
            providers: $app->make(AiProviders::class),
            instructions: (string) file_get_contents(resource_path('orquestador/instrucciones-etapa.md')),
            contextWindow: config('agent.model.context_window'),
            historyTrimRatio: config('agent.model.history_trim_ratio'),
            leaseSeconds: config('agent.lease_seconds'),
            limits: config('agent.limits.stage'),
            commandTool: $app->make(StageCommandTool::class),
            readTools: [$app->make(ReadFileTool::class), $app->make(ListFilesTool::class), $app->make(SearchFilesTool::class)],
        ));
        $this->app->bind(ConversationTurn::class, fn (Application $app) => new ConversationTurn(
            agents: $app->make(ConversationAgent::class),
            proposals: $app->make(PlanProposals::class),
            lockSeconds: config('agent.turn_lock_seconds'),
            classifier: config('agent.helpers.classifier.enabled') ? $app->make(RequestClassifier::class) : null,
            summarizes: config('agent.helpers.summary.enabled'),
        ));
        $this->app->bind(RequestClassifier::class, fn (Application $app) => new RequestClassifier(
            providers: $app->make(AiProviders::class),
            instructions: (string) file_get_contents(resource_path('orquestador/instrucciones-clasificador.md')),
            timeout: config('agent.helpers.classifier.timeout'),
        ));
        $this->app->bind(SummaryAgent::class, fn (Application $app) => new SummaryAgent(
            providers: $app->make(AiProviders::class),
            instructions: (string) file_get_contents(resource_path('orquestador/instrucciones-resumen.md')),
            inputChars: config('agent.helpers.summary.input_chars'),
            messageChars: config('agent.helpers.summary.message_chars'),
            summaryChars: config('agent.helpers.summary.summary_chars'),
            timeout: config('agent.helpers.summary.timeout'),
        ));
    }
}
