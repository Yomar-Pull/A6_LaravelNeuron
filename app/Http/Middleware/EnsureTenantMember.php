<?php

namespace App\Http\Middleware;

use App\Enums\TenantStatus;
use App\Enums\UserStatus;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * El `{tenant}` de la ruta (slug) tiene que ser el del usuario: cada cuenta es de un solo tenant.
 *
 * - Otro tenant, o uno que no existe → 404: no se revela qué tenants existen.
 * - Cuenta o tenant suspendidos → 403 con el motivo: el usuario ya sabe que existe.
 *
 * Corre antes de `SubstituteBindings` (ver bootstrap/app.php), así el resto de parámetros de la ruta
 * (p. ej. `{conversation}`) se resuelven ya filtrados por este tenant.
 */
class EnsureTenantMember
{
    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $tenant = $user->tenant;
        abort_if($tenant->slug !== (string) $request->route('tenant'), 404);

        abort_if($user->estado !== UserStatus::Active, 403, 'Tu cuenta está suspendida.');
        abort_if($tenant->estado !== TenantStatus::Active, 403, 'Este tenant está suspendido.');

        // El tenant queda en el contexto; se quita de la ruta para no llegar a los controladores como argumento.
        $this->context->set($tenant);
        $request->route()->forgetParameter('tenant');

        return $next($request);
    }
}
