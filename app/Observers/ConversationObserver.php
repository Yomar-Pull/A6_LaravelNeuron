<?php

namespace App\Observers;

use App\Models\AgentMessage;
use App\Models\Conversation;
use App\Models\ExecutionStage;

/**
 * Borrar una conversación borra también el historial de su hilo y el de los hilos de sus etapas. Se
 * hace antes de borrarla: después, la base ya borró en cascada las etapas y no quedan sus ids.
 */
class ConversationObserver
{
    public function deleting(Conversation $conversation): void
    {
        $stages = ExecutionStage::query()
            ->whereHas('plan', fn ($plan) => $plan->where('conversacion_id', $conversation->getKey()))
            ->pluck('id');
        AgentMessage::whereIn('thread_id', [$conversation->getKey(), ...$stages])->delete();
    }
}
