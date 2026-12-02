<?php

namespace App\Policies;

use App\Models\Conversation;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * La empresa ya la separa su base de datos; aquí se decide la propiedad: dentro
 * del tenant, una conversación solo existe para su dueño. A otro miembro se le responde 404 como si no
 * existiera, para no revelar qué identificadores son válidos.
 */
final class ConversationPolicy
{
    public function view(User $user, Conversation $conversation): Response
    {
        return $conversation->belongsToUser($user) ? Response::allow() : Response::denyAsNotFound();
    }

    public function sendMessage(User $user, Conversation $conversation): Response
    {
        return $this->view($user, $conversation);
    }
}
