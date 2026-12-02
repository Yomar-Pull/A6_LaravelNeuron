<?php

namespace App\Services\Agent;

use App\Models\AgentRun;
use App\Models\Conversation;
use NeuronAI\Agent\Agent;
use NeuronAI\Agent\Events\AgentStartEvent;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Workflow\Persistence\EloquentPersistence;
use NeuronAI\Workflow\WorkflowRunSnapshot;
use NeuronAI\Workflow\WorkflowStatus;

/**
 * La respuesta que quedó a medias en una conversación y se puede continuar (ConversationTurn::resume):
 * falló, o su proceso murió y ya venció su lease. Mirarla no necesita clave de IA.
 */
final class UnfinishedTurn
{
    public static function of(Conversation $conversation): ?WorkflowRunSnapshot
    {
        $run = Agent::make()
            ->setThreadId($conversation->getKey())
            ->setPersistence(new EloquentPersistence(AgentRun::class))
            ->inspect();

        return $run !== null && self::canContinue($run) ? $run : null;
    }

    public static function canContinue(WorkflowRunSnapshot $run): bool
    {
        return $run->status === WorkflowStatus::Failed
            || ($run->status === WorkflowStatus::Running && ($run->leaseExpiresAt ?? PHP_INT_MAX) <= time());
    }

    /** @return list<Message> los mensajes con los que empezó; el historial los tiene desde la primera respuesta del modelo */
    public static function question(WorkflowRunSnapshot $run): array
    {
        return $run->startEvent instanceof AgentStartEvent ? array_values($run->startEvent->messages) : [];
    }
}
