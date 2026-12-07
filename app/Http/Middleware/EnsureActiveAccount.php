<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lo que stancl no comprueba: una cuenta o una empresa suspendida no entra (403 con el motivo). Corre
 * después de autenticar; la empresa ya la fijó InitializeTenancyByRequestData.
 */
class EnsureActiveAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $reason = $request->user()->blockedReason();
        abort_if($reason !== null, 403, (string) $reason);

        return $next($request);
    }
}
