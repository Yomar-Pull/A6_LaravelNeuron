<?php

namespace App\Services\Plans;

/**
 * Lo que una etapa no lee aunque esté en sus rutas: contraseñas, claves y la carpeta de git (por nombre:
 * una clave escrita dentro de un archivo común no se detecta), y los archivos con otro nombre en el disco.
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

    /**
     * Si el archivo tiene más de un nombre en el disco (un enlace duro). No se puede saber dónde está el
     * otro: puede ser un archivo protegido o de fuera de las rutas, y realpath() no lo resuelve.
     */
    public static function hasOtherName(string $file): bool
    {
        // El worker vive mucho: sin esto, PHP puede responder con lo que vio antes.
        clearstatcache(true, $file);

        return is_file($file) && (@stat($file)['nlink'] ?? 2) > 1;
    }

    /** Si una etapa no puede ver el contenido de `$path`, relativo a la raíz del repositorio. */
    public static function hides(string $root, string $path): bool
    {
        return self::covers($path) || self::hasOtherName("{$root}/{$path}");
    }
}
