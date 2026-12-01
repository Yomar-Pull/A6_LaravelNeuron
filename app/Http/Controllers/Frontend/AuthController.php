<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Http\Resources\Frontend\UserResource;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Sesión del frontend: el mismo token de Passport que /api/v1, pero dentro del tenant de `X-Tenant` y
 * con las respuestas del contrato del frontend.
 */
class AuthController extends Controller
{
    /** Un usuario de otro tenant recibe el mismo error que una contraseña incorrecta. */
    public function login(Request $request, TenantContext $context): JsonResponse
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
        if (! $valid || $user?->tenant_id !== $context->id()) {
            throw ValidationException::withMessages(['email' => __('auth.failed')]);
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

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }
}
