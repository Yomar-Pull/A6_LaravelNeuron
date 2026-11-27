<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\TenantResource;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Tokens de Passport para la API. El cliente (web, cli…) los pide con email y contraseña. El flujo
 * OAuth completo no está activo todavía; Passport lo permite cuando haga falta.
 */
class AuthController extends Controller
{
    /** Token personal de Passport con el nombre del cliente; dura `Passport::personalAccessTokensExpireIn`. */
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
            'cliente' => ['required', 'string', 'max:100'],
        ]);

        $guard = Auth::guard('web');
        if (! $guard->validate(['email' => $validated['email'], 'password' => $validated['password']])) {
            // El mismo error para usuario inexistente y contraseña incorrecta.
            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        /** @var User $user */
        $user = $guard->getLastAttempted();
        $token = $user->createToken($validated['cliente']);

        return response()->json([
            'token' => $token->accessToken,
            'expiraEn' => $token->getToken()->expires_at,
            'usuario' => new UserResource($user),
        ], 201);
    }

    /** Usuario del token y su tenant. */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'usuario' => new UserResource($user),
            'tenant' => new TenantResource($user->tenant),
        ]);
    }

    /** Revoca el token actual; los demás clientes del usuario siguen activos. */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->revoke();

        return response()->json(status: 204);
    }
}
