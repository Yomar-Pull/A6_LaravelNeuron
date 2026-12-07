<?php

namespace App\Plans\Paths;

/**
 * Cómo está escrita una ruta, sin tocar el disco ni resolver enlaces. Al ejecutar, RepositoryPaths
 * confina la ruta real.
 */
final class PathRules
{
    /** Las carpetas del servidor que una instrucción no debería nombrar. */
    private const SERVER = 'etc|tmp|var|usr|home|root|private|proc|sys|dev|opt|bin|sbin|mnt|srv|boot|Users|Library|System|Volumes';

    /**
     * Por qué una etapa no puede declarar esa ruta, o null si puede. Una ruta protegida se rechaza aquí y no
     * al ejecutar: ninguna herramienta la va a leer, así que el plan no debe llegar a pedir aprobación.
     */
    public static function problemWith(string $path): ?string
    {
        $relative = self::relative($path);

        return match (true) {
            $relative === null => 'La ruta debe ser relativa al repositorio y concreta.',
            RepositoryPaths::isProtected($relative) => 'La ruta es de archivos protegidos (.git, .env, claves o contraseñas): ninguna etapa puede leerla.',
            default => null,
        };
    }

    /**
     * Una ruta que declara una etapa, normalizada (`./src//app/` → `src/app`), o null si no es relativa al
     * repositorio, segura y concreta.
     */
    public static function relative(string $path): ?string
    {
        // Barra invertida, unidad (C:), comodines y caracteres de control.
        if (trim($path) === '' || preg_match('/[\\\\:*?\[\]{}\x00-\x1f\x7f]/', $path) || str_starts_with($path, '/')) {
            return null;
        }
        $segments = array_values(array_filter(explode('/', $path), fn (string $segment) => $segment !== '' && $segment !== '.'));

        // `..` puede salir del repo; `.` o vacío pedirían el repo entero sin decir qué se toca.
        return $segments === [] || in_array('..', $segments, true) ? null : implode('/', $segments);
    }

    /**
     * Las rutas claramente prohibidas que nombran las instrucciones de una etapa: las que salen del
     * repositorio con `..`, las de la carpeta personal (`~/`) y las de carpetas del servidor (`/etc/…`).
     *
     * Es un aviso temprano, para no pedir que se apruebe un plan que se va a rechazar; no entiende el texto
     * ni lo cubre todo. La protección es la de cada herramienta al ejecutar. Una ruta como `/api/salud` no
     * cuenta: puede ser una URL.
     *
     * @return list<string>
     */
    public static function forbiddenIn(string $prompt): array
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
