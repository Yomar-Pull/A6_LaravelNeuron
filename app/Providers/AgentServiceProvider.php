<?php

namespace App\Providers;

use App\Services\Agent\ConversationAgent;
use App\Services\Agent\ConversationTurn;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Providers\Anthropic\Anthropic;

/**
 * Cómo se construye el agente. Se usa bind (no singleton): cada turno lee la configuración vigente y
 * no comparte estado con otro. Los tests reemplazan el proveedor por el FakeAIProvider de NeuronAI.
 */
class AgentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AIProviderInterface::class, fn () => new Anthropic(
            key: (string) config('agent.model.key'),
            model: config('agent.model.name'),
            max_tokens: config('agent.model.max_tokens'),
        ));
        $this->app->bind(ConversationAgent::class, fn (Application $app) => new ConversationAgent(
            provider: $app->make(AIProviderInterface::class),
            instructions: (string) file_get_contents(resource_path('orquestador/instrucciones-planificacion.md')),
            contextWindow: config('agent.model.context_window'),
            historyTrimRatio: config('agent.model.history_trim_ratio'),
        ));
        $this->app->bind(ConversationTurn::class, fn (Application $app) => new ConversationTurn(
            agents: $app->make(ConversationAgent::class),
            lockSeconds: config('agent.turn_lock_seconds'),
        ));
    }
}
