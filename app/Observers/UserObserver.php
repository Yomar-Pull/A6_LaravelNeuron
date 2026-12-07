<?php

namespace App\Observers;

use App\Enums\UserStatus;
use App\Models\User;
use App\Permissions\AccountSuspension;

/** Suspender una cuenta la deja fuera en el acto: sin sesiones abiertas ni trabajo corriendo. */
class UserObserver
{
    public function __construct(private readonly AccountSuspension $suspension) {}

    public function updated(User $user): void
    {
        if ($user->wasChanged('estado') && $user->estado === UserStatus::Suspended) {
            $this->suspension->cutOff($user);
        }
    }
}
