<?php

namespace App\Permissions;

use App\Exceptions\AccountSuspended;
use App\Models\User;
use Illuminate\Http\Request;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\ServerBag;

/**
 * Por qué una sesión ya no sirve, cuando Passport solo dice 401. Al suspender a alguien se cierran sus
 * sesiones (AccountSuspension), así que su próxima petición llega con un token revocado: si es de una
 * cuenta o empresa suspendida, se le responde 403 ACCOUNT_SUSPENDED y el frontend dice "suspendida" en vez
 * de "tu sesión venció". Al reactivarla, el mismo token vuelve a ser un 401 común.
 *
 * Solo se cree a un token firmado por Passport: su id (`jti`) es secreto, así que nadie averigua si otra
 * cuenta está suspendida sin haber tenido su token.
 */
final class SuspendedSession
{
    public function of(Request $request): ?AccountSuspended
    {
        $tokenId = tenant() === null ? null : $this->tokenId($this->bearer($request));
        $token = $tokenId === null ? null : Passport::token()->newQuery()->find($tokenId);
        $user = $token?->revoked ? User::query()->find($token->user_id) : null;

        return $user === null || $user->isActive() ? null : AccountSuspended::of($user);
    }

    /**
     * El token como llegó: Passport borra el header Authorization de la petición cuando lo rechaza, así que
     * se lee de las variables del servidor, de donde Symfony arma los headers.
     */
    private function bearer(Request $request): string
    {
        $header = (string) ((new ServerBag($request->server->all()))->getHeaders()['AUTHORIZATION'] ?? '');

        return stripos($header, 'Bearer ') === 0 ? substr($header, 7) : '';
    }

    /** El id del token, si es un JWT con la firma de Passport. */
    private function tokenId(string $jwt): ?string
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }
        [$header, $claims, $signature] = $parts;
        $signed = openssl_verify("{$header}.{$claims}", self::decode($signature), $this->publicKey(), OPENSSL_ALGO_SHA256) === 1;
        $id = $signed ? (json_decode(self::decode($claims), true)['jti'] ?? null) : null;

        return is_string($id) ? $id : null;
    }

    /** La misma clave con que Passport valida los tokens (PassportServiceProvider::makeCryptKey). */
    private function publicKey(): string
    {
        $key = str_replace('\\n', "\n", (string) config('passport.public_key'));

        return $key !== '' ? $key : (string) file_get_contents(Passport::keyPath('oauth-public.key'));
    }

    private static function decode(string $base64Url): string
    {
        return (string) base64_decode(strtr($base64Url, '-_', '+/'));
    }
}
