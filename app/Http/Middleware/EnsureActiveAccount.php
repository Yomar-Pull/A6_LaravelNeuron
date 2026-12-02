<?php

namespace App\Http\Middleware;

use App\Enums\UserStatus;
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
        $user = $request->user();

        abort_if($user->estado !== UserStatus::Active, 403, 'Tu cuenta está suspendida.');
        abort_if(! $user->isActive(), 403, 'Esta empresa está suspendida.');

        return $next($request);
    }
}
