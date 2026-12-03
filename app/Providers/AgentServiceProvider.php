<?php

namespace App\Providers;

use App\Models\AiKey;
use App\Neuron\Agents\ConversationAgent;
use App\Neuron\ConversationTurn;
use App\Neuron\Providers\AiProviders;
use App\Neuron\Providers\ProviderFactory;
use App\Neuron\Tools\ExecutionPlanTool;
use App\Neuron\Tools\ListFilesTool;
use App\Neuron\Tools\ReadFileTool;
use App\Neuron\Tools\SearchFilesTool;
use App\Neuron\Tools\StageCommandTool;
use App\Plans\PlanCatalog;
use App\Plans\PlanExecution;
use App\Plans\PlanProposals;
use App\Plans\PlanRegistry;
use App\Plans\PlanValidator;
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
        $this->app->bind(ConversationTurn::class, fn (Application $app) => new ConversationTurn(
            agents: $app->make(ConversationAgent::class),
            proposals: $app->make(PlanProposals::class),
            lockSeconds: config('agent.turn_lock_seconds'),
        ));
    }
}
