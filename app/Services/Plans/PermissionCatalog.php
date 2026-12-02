<?php

namespace App\Services\Plans;

use App\Models\Permission;

/**
 * Los permisos que el código comprueba. Cada empresa decide qué roles los tienen, pero no inventa otros:
 * un permiso que nadie comprueba no protege nada.
 */
final class PermissionCatalog
{
    public const READ = 'repository.read';

    public const WRITE = 'repository.write';

    public const CREATE_PLAN = 'plan.create';

    public const APPROVE_PLAN = 'plan.approve';

    public const PERMISSIONS = [
        self::READ => 'Ver el repositorio',
        self::WRITE => 'Modificar el repositorio',
        self::CREATE_PLAN => 'Proponer planes',
        self::APPROVE_PLAN => 'Aprobar planes',
    ];

    /** Crea los que falten y actualiza sus nombres. Nunca borra. */
    public static function sync(): void
    {
        foreach (self::PERMISSIONS as $name => $label) {
            Permission::query()->updateOrCreate(['name' => $name], ['label' => $label]);
        }
    }
}
