<?php

namespace App\Http\Middleware;

use App\Enums\TenantStatus;
use App\Enums\UserStatus;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantNotFound;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * El tenant de las rutas del frontend (el contrato compartido con A5): viaja en el header `X-Tenant`
 * con su slug, en vez de en la URL como en /api/v1.
 *
 * - Sin header, o un tenant que no existe → 404 TENANT_NOT_FOUND.
 * - Un token de un usuario de otro tenant → 401: el token solo sirve con el tenant que lo emitió.
 * - Cuenta o tenant suspendidos → 403 con el motivo.
 *
 * Corre después de autenticar y antes de `SubstituteBindings` (ver bootstrap/app.php), así
 * `{conversation}` se resuelve ya filtrado por este tenant.
 */
class EnsureTenantFromHeader
{
    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenant = Tenant::query()->where('slug', (string) $request->header('X-Tenant'))->first() ?? throw new TenantNotFound;

        $user = $request->user();
        if ($user !== null) {
            if ($user->tenant_id !== $tenant->id) {
                throw new AuthenticationException;
            }
            abort_if($user->estado !== UserStatus::Active, 403, 'Tu cuenta está suspendida.');
            abort_if($tenant->estado !== TenantStatus::Active, 403, 'Este tenant está suspendido.');
        }

        $this->context->set($tenant);

        return $next($request);
    }
}
