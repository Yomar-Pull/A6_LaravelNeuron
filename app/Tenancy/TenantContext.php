<?php

namespace App\Tenancy;

use App\Models\Tenant;

/**
 * El tenant de la petición en curso. Lo fija `EnsureTenantMember` a partir de la ruta y lo leen el
 * scope de los modelos y las herramientas. Se registra como `scoped`: uno por petición o trabajo.
 */
final class TenantContext
{
    private ?Tenant $tenant = null;

    public function set(Tenant $tenant): void
    {
        $this->tenant = $tenant;
    }

    public function has(): bool
    {
        return $this->tenant !== null;
    }

    public function tenant(): Tenant
    {
        return $this->tenant ?? throw new MissingTenantContext;
    }

    public function id(): string
    {
        return $this->tenant()->id;
    }
}
