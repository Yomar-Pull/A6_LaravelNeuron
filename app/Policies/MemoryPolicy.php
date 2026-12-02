<?php

namespace App\Policies;

use App\Models\Memory;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Una memoria es solo de su usuario. A cualquier otro se le responde 404, como si no existiera (igual
 * que ConversationPolicy y PlanProposalPolicy). El tenant ya lo filtran la ruta y el modelo.
 */
final class MemoryPolicy
{
    public function delete(User $user, Memory $memory): Response
    {
        return $memory->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }
}
