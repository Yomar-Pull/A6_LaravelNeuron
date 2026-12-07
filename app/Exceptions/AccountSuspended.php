<?php

namespace App\Exceptions;

use App\Enums\UserStatus;
use App\Models\User;

/**
 * La cuenta del usuario o su empresa están suspendidas: no entra ni usa nada. Tiene su propio código para
 * que el frontend cierre la sesión y no lo confunda con otro 403 (un plan que ya no se puede aprobar).
 */
final class AccountSuspended extends ExpectedError
{
    /** El motivo es el de su cuenta si está suspendida; si no, el de su empresa. */
    public static function of(User $user): self
    {
        return new self(403, 'ACCOUNT_SUSPENDED', $user->estado === UserStatus::Active
            ? 'Esta empresa está suspendida.'
            : 'Tu cuenta está suspendida.');
    }
}
