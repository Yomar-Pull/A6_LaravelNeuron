<?php

namespace App\Providers;

use App\Neuron\Agents\ConversationAgent;
use App\Neuron\ConversationTurn;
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

/**
 * Cómo se construye el agente. Se usa bind (no singleton): cada turno lee la configuración vigente y
 * no comparte estado con otro. El proveedor de IA no se enlaza aquí: cada agente crea el suyo con las
 * claves de su usuario (AiProviders).
 */
class AgentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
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
