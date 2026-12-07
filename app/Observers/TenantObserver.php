<?php

namespace App\Observers;

use App\Enums\TenantStatus;
use App\Models\Tenant;
use App\Permissions\AccountSuspension;

/** Suspender una empresa deja fuera en el acto a todos sus usuarios: sin sesiones abiertas ni trabajo corriendo. */
class TenantObserver
{
    public function __construct(private readonly AccountSuspension $suspension) {}

    public function updated(Tenant $tenant): void
    {
        if (! $tenant->wasChanged('estado') || $tenant->estado !== TenantStatus::Suspended) {
            return;
        }
        $cutOffEveryone = fn () => $this->suspension->cutOffEveryone();
        // Sus usuarios, sus sesiones y sus planes están en la base de la empresa.
        tenant('id') === $tenant->getTenantKey() ? $cutOffEveryone() : $tenant->run($cutOffEveryone);
    }
}
