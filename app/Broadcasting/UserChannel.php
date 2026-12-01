<?php

namespace App\Broadcasting;

use App\Enums\TenantStatus;
use App\Enums\UserStatus;
use App\Models\User;

/**
 * El canal privado de un usuario: `tenant.{tenantId}.user.{userId}`, el mismo nombre que en Laravel AI
 * SDK, así un mismo frontend sirve para las dos alternativas. Por él llegará lo que ese usuario ve en
 * tiempo real (respuesta del agente, avance de sus planes).
 *
 * Solo entra el propio usuario, de ese tenant, con la cuenta y el tenant activos: las mismas reglas que
 * EnsureTenantMember para la API. Lo registra routes/channels.php y lo autoriza POST /api/broadcasting/auth.
 */
final class UserChannel
{
    /** El nombre del canal de un usuario, para publicar en él (`new PrivateChannel(UserChannel::name($user))`). */
    public static function name(User $user): string
    {
        return "tenant.{$user->tenant_id}.user.{$user->id}";
    }

    public function join(User $user, string $tenantId, string $userId): bool
    {
        return (string) $user->id === $userId
            && $user->tenant_id === $tenantId
            && $user->estado === UserStatus::Active
            && $user->tenant->estado === TenantStatus::Active;
    }
}
