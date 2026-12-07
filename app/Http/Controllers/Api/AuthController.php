<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\AccountSuspended;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Sesión del frontend: un token de Passport de la empresa de `X-Tenant` y
 * con las respuestas del contrato del frontend.
 */
class AuthController extends Controller
{
    /** Busca al usuario en la base de la empresa: uno de otra empresa no existe aquí. Una cuenta suspendida recibe 403. */
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
            'deviceName' => ['nullable', 'string', 'max:100'],
        ]);

        $guard = Auth::guard('web');
        $valid = $guard->validate(['email' => $validated['email'], 'password' => $validated['password']]);
        /** @var User|null $user */
        $user = $guard->getLastAttempted();
        if (! $valid) {
            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }
        // Las mismas reglas que EnsureActiveAccount: con la cuenta o la empresa suspendida no hay token. Solo con
        // la contraseña correcta se dice que está suspendida: si no, se sabría qué cuentas existen.
        if (! $user->isActive()) {
            throw AccountSuspended::of($user);
        }

        $token = $user->createToken($validated['deviceName'] ?? 'Web');

        return response()->json([
            'token' => $token->accessToken,
            'tokenType' => 'Bearer',
            'expiresAt' => $token->getToken()->expires_at?->toIso8601String(),
            'user' => new UserResource($user),
        ]);
    }

    /** Revoca solo el token de la petición; las demás sesiones siguen activas. */
    public function logout(Request $request): Response
    {
        $request->user()->currentAccessToken()->revoke();

        return response()->noContent();
    }
}
