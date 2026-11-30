<?php

namespace App\Tenancy;

use App\Models\Tenant;
use Fiber;
use WeakMap;

/**
 * El tenant de la petición en curso. Lo fija `EnsureTenantMember` a partir de la ruta y lo leen el
 * scope de los modelos y las herramientas. Se registra como `scoped`: uno por petición o trabajo.
 *
 * En el worker asíncrono varios jobs comparten el proceso, cada uno en su fiber: el tenant que fija un
 * fiber solo lo ve ese fiber, así un job no consulta con el tenant de otro mientras espera al modelo.
 * Un fiber que no fijó ninguno ve el del proceso.
 */
final class TenantContext
{
    private ?Tenant $tenant = null;
    /** @var WeakMap<Fiber, Tenant> */
    private WeakMap $fibers;
    public function __construct()
    {
        $this->fibers = new WeakMap;
    }
    public function set(Tenant $tenant): void
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            $this->tenant = $tenant;
        } else {
            $this->fibers[$fiber] = $tenant;
        }
    }
    public function has(): bool
    {
        return $this->current() !== null;
    }
    public function tenant(): Tenant
    {
        return $this->current() ?? throw new MissingTenantContext;
    }
    public function id(): string
    {
        return $this->tenant()->id;
    }
    private function current(): ?Tenant
    {
        $fiber = Fiber::getCurrent();

        return ($fiber !== null ? $this->fibers[$fiber] ?? null : null) ?? $this->tenant;
    }
}
