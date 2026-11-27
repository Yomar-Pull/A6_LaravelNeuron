<?php

namespace App\Services\Agent;

use App\Models\AgentMessage;
use App\Models\AgentRun;
use App\Models\Conversation;
use App\Services\Agent\Tools\ExecutionPlanTool;
use NeuronAI\Agent\Agent;
use NeuronAI\Chat\History\EloquentMessageStore;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Workflow\Persistence\EloquentPersistence;

/**
 * Arma el agente de NeuronAI de una conversación. Es el único lugar que conoce cómo se configura
 * NeuronAI: el hilo es la conversación, y el historial y las ejecuciones quedan en nuestras tablas,
 * filtradas por el tenant del contexto como cualquier otro modelo. Sus herramientas reciben el
 * usuario de la conversación, no el que diga el modelo.
 */
final readonly class ConversationAgent
{
    public function __construct(
        private AIProviderInterface $provider,
        private string $instructions,
        private int $contextWindow,
        private float $historyTrimRatio,
        private ExecutionPlanTool $planTool,
    ) {}
    public function for(Conversation $conversation): Agent
    {
        return Agent::make()
            ->setThreadId($conversation->getKey())
            ->setAiProvider($this->provider)
            ->setInstructions($this->instructions)
            ->setMessageStore(new EloquentMessageStore(AgentMessage::class))
            ->setPersistence(new EloquentPersistence(AgentRun::class))
            ->setContextWindow($this->contextWindow)
            ->setHistoryTrimRatio($this->historyTrimRatio)
            ->addTool($this->planTool->for(RunContext::for($conversation)));
    }
}
