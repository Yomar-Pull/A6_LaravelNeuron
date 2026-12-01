<?php

namespace App\Policies;

use App\Models\AiKey;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Una clave de IA es solo de su dueño: nadie más la ve, la cambia ni la borra. A cualquier otro se le
 * responde 404, como si no existiera. El tenant ya lo filtran la ruta y el modelo.
 */
final class AiKeyPolicy
{
    public function manage(User $user, AiKey $key): Response
    {
        return $key->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }
}
