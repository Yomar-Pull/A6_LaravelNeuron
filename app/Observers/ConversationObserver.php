<?php

namespace App\Observers;

use App\Models\AgentMessage;
use App\Models\AgentRun;
use App\Models\Conversation;
use App\Models\ExecutionStage;

/**
 * Borrar una conversación borra también lo que NeuronAI guardó de su hilo y de los hilos de sus etapas:
 * el historial y las ejecuciones que quedaron en pausa o a medias (traen los mensajes del usuario). Se
 * hace antes de borrarla: después, la base ya borró en cascada las etapas y no quedan sus ids.
 */
class ConversationObserver
{
    public function deleting(Conversation $conversation): void
    {
        $stages = ExecutionStage::query()
            ->whereHas('plan', fn ($plan) => $plan->where('conversacion_id', $conversation->getKey()))
            ->pluck('id');
        $threads = [$conversation->getKey(), ...$stages];
        AgentMessage::whereIn('thread_id', $threads)->delete();
        // EloquentPersistence guarda el id del hilo en hexadecimal.
        AgentRun::whereIn('partition', array_map(bin2hex(...), $threads))->delete();
    }
}
