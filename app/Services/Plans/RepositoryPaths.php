<?php

namespace App\Services\Plans;

/**
 * Las rutas reales dentro de un repositorio. PathRules revisa la forma de una ruta; esto revisa el
 * disco y resuelve los enlaces simbólicos, así que un enlace que apunta fuera del repositorio, o fuera
 * de las rutas de la etapa, no pasa aunque su nombre esté dentro. Lo usan las herramientas de las etapas.
 */
final class RepositoryPaths
{
    /** La carpeta real del repositorio (`ruta_raiz` con sus enlaces resueltos), o null si no está en este servidor. */
    public static function root(string $configuredRoot): ?string
    {
        $real = $configuredRoot === '' ? false : realpath($configuredRoot);

        return $real !== false && is_dir($real) ? $real : null;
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
}
