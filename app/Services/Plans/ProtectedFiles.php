<?php

namespace App\Services\Plans;

/**
 * Lo que una etapa no lee aunque esté en sus rutas: contraseñas, claves y la carpeta de git. Es por
 * nombre: una clave escrita dentro de un archivo común no se detecta.
 */
final class ProtectedFiles
{
    private const NAMES = '/^(\.env(\..+)?|\.git|\.ssh|\.aws|\.gnupg|\.netrc|\.npmrc|\.pypirc|\.pgpass|\.htpasswd|\.git-credentials|auth\.json|credentials(\..+)?|id_(rsa|dsa|ecdsa|ed25519)(\..+)?|.+\.(pem|key|p12|pfx|jks|keystore|kdbx|sqlite3?))$/';

    /** Si la ruta, o una carpeta por la que pasa, está protegida. Las plantillas (`.env.example`) no. */
    public static function covers(string $path): bool
    {
        return array_any(
            explode('/', mb_strtolower($path)),
            fn (string $segment) => preg_match(self::NAMES, $segment) === 1 && preg_match('/^\.env\.(example|dist|sample)$/', $segment) !== 1,
        );
    }
}
