<?php

namespace App\Services\Plans;

/**
 * Las rutas que declara una etapa: relativas al repositorio y concretas. Es una comprobación léxica
 * (no toca el disco ni resuelve enlaces). Al ejecutar, RepositoryPaths confina la ruta real.
 */
final class PathRules
{
    /** La ruta normalizada (`./src//app/` → `src/app`), o null si no es relativa, segura y concreta. */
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
}
