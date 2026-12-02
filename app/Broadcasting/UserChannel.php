<?php

namespace App\Broadcasting;

use App\Models\User;

/**
 * El canal privado de un usuario: `tenant.{tenantId}.user.{userId}`, el mismo nombre que en Laravel AI
 * SDK, así un mismo frontend sirve para las dos alternativas. Por él llegará lo que ese usuario ve en
 * tiempo real (respuesta del agente, avance de sus planes).
 *
 * Solo entra el propio usuario, de ese tenant, con la cuenta y el tenant activos: las mismas reglas que
 * EnsureActiveAccount para la API. Lo registra routes/channels.php y lo autoriza POST /api/broadcasting/auth.
 */
final class UserChannel
{
    /** El nombre del canal de un usuario, para publicar en él (`new PrivateChannel(UserChannel::name($user))`). */
    public static function name(User $user): string
    {
        return 'tenant.'.tenant('id').".user.{$user->id}";
    }

    public function join(User $user, string $tenantId, string $userId): bool
    {
        return (string) $user->id === $userId
            && tenant('id') === $tenantId
            && $user->isActive();
    }
}
