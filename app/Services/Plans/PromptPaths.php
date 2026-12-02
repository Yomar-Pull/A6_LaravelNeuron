<?php

namespace App\Services\Plans;

/**
 * Las rutas claramente prohibidas que nombran las instrucciones de una etapa: las que salen del
 * repositorio con `..`, las de la carpeta personal (`~/`) y las de carpetas del servidor (`/etc/…`).
 *
 * Es un aviso temprano, para no pedir que se apruebe un plan que se va a rechazar; no entiende el texto
 * ni lo cubre todo. La protección es la de cada herramienta al ejecutar. Una ruta como `/api/salud` no
 * cuenta: puede ser una URL.
 */
final class PromptPaths
{
    private const SERVER = 'etc|tmp|var|usr|home|root|private|proc|sys|dev|opt|bin|sbin|mnt|srv|boot|Users|Library|System|Volumes';

    /** @return list<string> */
    public static function forbidden(string $prompt): array
    {
        preg_match_all('#(?<![\w./:@-])(?:~/[\w./-]+|/(?:'.self::SERVER.')/[\w./-]+|(?:[\w.-]+/)*\.\.(?=/|$|[\s"\'`,;:)\]])(?:/[\w.-]*)*)#u', $prompt, $found);

        return array_values(array_unique(array_filter(
            array_map(fn (string $path) => rtrim($path, '.,') === '' ? $path : rtrim($path, ','), $found[0]),
            fn (string $path) => str_starts_with($path, '/') || str_starts_with($path, '~') || self::leaves($path),
        )));
    }

    /** `../otro` sale del repositorio; `src/../docs` no. */
    private static function leaves(string $path): bool
    {
        $depth = 0;
        foreach (explode('/', $path) as $segment) {
            $depth += match ($segment) {
                '', '.' => 0,
                '..' => -1,
                default => 1,
            };
            if ($depth < 0) {
                return str_contains($path, '/');
            }
        }

        return false;
    }
}
