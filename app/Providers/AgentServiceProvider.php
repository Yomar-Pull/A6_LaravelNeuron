<?php

namespace App\Providers;

use App\Neuron\Agents\ConversationAgent;
use App\Neuron\ConversationTurn;
use App\Plans\PlanProposals;
use App\Plans\PlanValidator;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Cómo se construye el agente. Se usa bind (no singleton): cada turno lee la configuración vigente y
 * no comparte estado con otro. Aquí no se enlazan ni el proveedor de IA ni las herramientas: cada agente
 * crea los suyos para su usuario.
 */
class AgentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PlanValidator::class, fn () => new PlanValidator(config('agent.plan_tool')));
        $this->app->bind(ConversationTurn::class, fn (Application $app) => new ConversationTurn(
            agents: $app->make(ConversationAgent::class),
            proposals: $app->make(PlanProposals::class),
            lockSeconds: config('agent.turn_lock_seconds'),
        ));
    }
}
