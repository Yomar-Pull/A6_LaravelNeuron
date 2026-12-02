<?php

namespace App\Policies;

use App\Models\PlanProposal;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Un plan es de quien es dueño de su conversación. A cualquier otro se le responde 404, como si no
 * existiera (igual que ConversationPolicy). La empresa ya la separa su base de datos.
 */
final class PlanProposalPolicy
{
    public function view(User $user, PlanProposal $plan): Response
    {
        return $plan->conversation?->belongsToUser($user) ? Response::allow() : Response::denyAsNotFound();
    }
}
