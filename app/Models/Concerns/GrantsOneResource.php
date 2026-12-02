<?php

namespace App\Models\Concerns;

use App\Services\Plans\PathRules;
use InvalidArgumentException;

/**
 * Un permiso da UN agente, o UN repositorio: entero o una carpeta (`ruta`), para `leer` o `escribir`. La
 * base lo exige. Un repositorio sin nivel se da solo para leer.
 */
trait GrantsOneResource
{
    public static function bootGrantsOneResource(): void
    {
        static::saving(function (self $permission): void {
            if ($permission->repositorio_id !== null) {
                $permission->nivel ??= 'leer';
            }
            if (($permission->ruta ?? '') !== '') {
                $permission->ruta = PathRules::relative($permission->ruta)
                    ?? throw new InvalidArgumentException('La carpeta de un permiso tiene que ser relativa al repositorio y concreta.');
            }
        });
    }
}
