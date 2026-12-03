<?php

namespace App\Neuron\Agents;

use App\Models\Conversation;
use App\Neuron\Exceptions\MissingAiKey;
use App\Neuron\Providers\AiProviders;
use App\Neuron\RunContext;
use App\Neuron\Tools\ExecutionPlanTool;
use App\Neuron\Tools\ReadMemoryTool;
use App\Neuron\Tools\SaveMemoryTool;
use App\Neuron\Tools\SearchMemoryTool;
use App\Neuron\TurnStops;
use NeuronAI\Providers\AIProviderInterface;

/**
 * El agente de una conversación: propone planes (`registrar_plan`) y usa la memoria del usuario. El hilo
 * es la conversación. Sus herramientas reciben el usuario de la conversación, no el que diga el modelo.
 */
final class ConversationAgent extends BaseAgent
{
    private Conversation $conversation;

    public function __construct(
        AiProviders $aiProviders,
        private readonly ExecutionPlanTool $planTool,
        private readonly SaveMemoryTool $saveMemory,
        private readonly SearchMemoryTool $searchMemory,
        private readonly ReadMemoryTool $readMemory,
    ) {
        parent::__construct($aiProviders);
    }

    /**
     * El agente de esa conversación. Sus claves de IA se buscan ya: sin ninguna, el turno no empieza.
     *
     * @throws MissingAiKey
     */
    public function forConversation(Conversation $conversation): static
    {
        $agent = $this->for($conversation->getKey());
        $agent->conversation = $conversation;

        return $agent->setAiProvider($agent->provider());
    }

    protected function provider(): AIProviderInterface
    {
        $conversationId = $this->conversation->getKey();

        return $this->aiProviders->for($this->conversation->user_id, fn (): bool => TurnStops::requested($conversationId));
    }

    protected function instructions(): string
    {
        return (string) file_get_contents(resource_path('orquestador/instrucciones-planificacion.md'));
    }

    protected function tools(): array
    {
        $context = RunContext::for($this->conversation);

        return [
            $this->planTool->for($context),
            $this->saveMemory->for($context),
            $this->searchMemory->for($context),
            $this->readMemory->for($context),
        ];
    }

    protected function limits(): array
    {
        return config('agent.limits.chat');
    }

    protected function afterInternalFailure(): string
    {
        return 'Avísale al usuario.';
    }
}
