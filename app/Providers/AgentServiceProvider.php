<?php

namespace App\Providers;

use App\Services\Agent\AnthropicProvider;
use App\Services\Agent\ConversationAgent;
use App\Services\Agent\ConversationTurn;
use App\Services\Agent\StageAgent;
use App\Services\Agent\Tools\ExecutionPlanTool;
use App\Services\Plans\PlanCatalog;
use App\Services\Plans\PlanExecution;
use App\Services\Plans\PlanRegistry;
use App\Services\Plans\PlanValidator;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use NeuronAI\HttpClient\Amp\AmpHttpClient;
use NeuronAI\Providers\AIProviderInterface;

/**
 * Cómo se construye el agente. Se usa bind (no singleton): cada turno lee la configuración vigente y
 * no comparte estado con otro. Los tests reemplazan el proveedor por el FakeAIProvider de NeuronAI.
 */
class AgentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AIProviderInterface::class, function () {
            $provider = new AnthropicProvider(
                key: (string) config('agent.model.key'),
                model: config('agent.model.name'),
                maxTokens: config('agent.model.max_tokens'),
                baseUri: config('agent.model.base_url'),
            );

            return config('agent.model.http_client') === 'amp' ? $provider->setHttpClient(new AmpHttpClient) : $provider;
        });
        $this->app->bind(PlanValidator::class, fn () => new PlanValidator(config('agent.plan_tool')));
        $this->app->bind(ExecutionPlanTool::class, fn (Application $app) => new ExecutionPlanTool(
            definitionPath: config('agent.plan_tool'),
            catalog: $app->make(PlanCatalog::class),
            validator: $app->make(PlanValidator::class),
            registry: $app->make(PlanRegistry::class),
            execution: $app->make(PlanExecution::class),
        ));
        $this->app->bind(ConversationAgent::class, fn (Application $app) => new ConversationAgent(
            provider: $app->make(AIProviderInterface::class),
            instructions: (string) file_get_contents(resource_path('orquestador/instrucciones-planificacion.md')),
            contextWindow: config('agent.model.context_window'),
            historyTrimRatio: config('agent.model.history_trim_ratio'),
            leaseSeconds: config('agent.lease_seconds'),
            planTool: $app->make(ExecutionPlanTool::class),
        ));
        $this->app->bind(StageAgent::class, fn (Application $app) => new StageAgent(
            provider: $app->make(AIProviderInterface::class),
            instructions: (string) file_get_contents(resource_path('orquestador/instrucciones-etapa.md')),
            contextWindow: config('agent.model.context_window'),
            historyTrimRatio: config('agent.model.history_trim_ratio'),
            leaseSeconds: config('agent.lease_seconds'),
        ));
        $this->app->bind(ConversationTurn::class, fn (Application $app) => new ConversationTurn(
            agents: $app->make(ConversationAgent::class),
            lockSeconds: config('agent.turn_lock_seconds'),
        ));
    }
}
