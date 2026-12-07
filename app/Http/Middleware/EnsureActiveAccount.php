<?php

namespace App\Http\Middleware;

use App\Exceptions\AccountSuspended;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lo que stancl no comprueba: una cuenta o una empresa suspendida no usa nada (403 ACCOUNT_SUSPENDED).
 * Corre después de autenticar; la empresa ya la fijó InitializeTenancyByRequestData.
 *
 * El token con que lo intentó deja de servir: aunque reactiven la cuenta, tendrá que iniciar sesión otra
 * vez. Al suspenderla por la app ya se revocan todos (AccountSuspension). Si la suspendieron directo en la
 * base, la base guarda cuándo (`suspendido_en`) y un token creado antes ya no sirve aunque nadie lo haya
 * usado durante la suspensión (401, como una sesión caducada).
 */
class EnsureActiveAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $token = $user->currentAccessToken();
        if (! $user->isActive()) {
            $token?->revoke();

            throw AccountSuspended::of($user);
        }

        $lastSuspension = collect([$user->suspendido_en, tenant('suspendido_en')])->filter()->max();
        if ($lastSuspension !== null && $token !== null && $this->predates($token->created_at, $lastSuspension)) {
            $token->revoke();

            throw new AuthenticationException;
        }

        return $next($request);
    }

    /**
     * El token se creó antes de la última suspensión (o en el mismo segundo: la base guarda los tokens sin
     * fracciones). Solo se consulta el token si hubo alguna suspensión.
     */
    private function predates(?CarbonInterface $tokenCreatedAt, CarbonInterface $lastSuspension): bool
    {
        return $tokenCreatedAt === null || $tokenCreatedAt->lessThanOrEqualTo($lastSuspension);
    }
}
