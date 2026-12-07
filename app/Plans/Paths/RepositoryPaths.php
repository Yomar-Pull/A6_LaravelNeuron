<?php

namespace App\Plans\Paths;

/**
 * Las rutas reales dentro de un repositorio. PathRules revisa la forma de una ruta; esto revisa el
 * disco y resuelve los enlaces simbólicos, así que un enlace que apunta fuera del repositorio, o fuera
 * de las rutas de la etapa, no pasa aunque su nombre esté dentro. Lo usan las herramientas de las etapas.
 *
 * También dice lo que una etapa no lee aunque esté en sus rutas: contraseñas, claves y la carpeta de git
 * (por nombre: una clave escrita dentro de un archivo común no se detecta), y los archivos con otro
 * nombre en el disco.
 */
final class RepositoryPaths
{
    private const PROTECTED_NAMES = '/^(\.env(\..+)?|\.git|\.ssh|\.aws|\.gnupg|\.netrc|\.npmrc|\.pypirc|\.pgpass|\.htpasswd|\.git-credentials|auth\.json|credentials(\..+)?|id_(rsa|dsa|ecdsa|ed25519)(\..+)?|.+\.(pem|key|p12|pfx|jks|keystore|kdbx|sqlite3?))$/';

    /**
     * La carpeta real del repositorio (`ruta_raiz` con sus enlaces resueltos), o null si no está en este
     * servidor o no está dentro de la carpeta de la empresa actual: los workers ven los repositorios de
     * todas, y un `ruta_raiz` de otra empresa no se lee.
     */
    public static function root(string $configuredRoot): ?string
    {
        $real = $configuredRoot === '' ? false : realpath($configuredRoot);
        $company = tenant('id') === null ? false : realpath(config('agent.repositories').'/'.tenant('id'));

        return $real !== false && $company !== false && is_dir($real) && str_starts_with($real, $company.'/') ? $real : null;
    }

    /**
     * Adónde lleva `$path` en el disco, relativo a la raíz, o null si no existe, sale del repositorio o
     * no queda dentro de ninguna de las rutas permitidas (las de la etapa).
     *
     * @param  string  $root  la carpeta real, de root()
     * @param  list<string>  $allowed
     */
    public static function inside(string $root, string $path, array $allowed): ?string
    {
        $relative = PathRules::relative($path);
        $real = $relative === null ? false : realpath($root.'/'.$relative);
        if ($real === false || ! str_starts_with($real, $root.'/')) {
            return null;
        }
        $resolved = substr($real, strlen($root) + 1);
        foreach ($allowed as $allowedPath) {
            $prefix = PathRules::relative($allowedPath);
            if ($prefix !== null && ($resolved === $prefix || str_starts_with($resolved, $prefix.'/'))) {
                return $resolved;
            }
        }

        return null;
    }

    /**
     * Si solo falta el archivo: su carpeta está dentro de las rutas permitidas. Fuera de ellas no se dice
     * si algo existe.
     *
     * @param  list<string>  $allowed
     */
    public static function isMissing(string $root, string $path, array $allowed): bool
    {
        $relative = PathRules::relative($path);

        return $relative !== null
            && self::inside($root, dirname($relative), $allowed) !== null
            && ! file_exists($root.'/'.$relative)
            && ! is_link($root.'/'.$relative);
    }

    /** Si la ruta, o una carpeta por la que pasa, está protegida por su nombre. Las plantillas (`.env.example`) no. */
    public static function isProtected(string $path): bool
    {
        return array_any(
            explode('/', mb_strtolower($path)),
            fn (string $segment) => preg_match(self::PROTECTED_NAMES, $segment) === 1 && preg_match('/^\.env\.(example|dist|sample)$/', $segment) !== 1,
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
        return self::isProtected($path) || self::hasOtherName("{$root}/{$path}");
    }
}
