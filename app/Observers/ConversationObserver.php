<?php

namespace App\Observers;

use App\Models\AgentMessage;
use App\Models\Conversation;

/** Borrar una conversación borra también el historial de su hilo en el agente. */
class ConversationObserver
{
    public function deleted(Conversation $conversation): void
    {
        AgentMessage::where('thread_id', $conversation->getKey())->delete();
    }
}
