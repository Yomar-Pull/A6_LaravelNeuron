<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\GrantsOneResource;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Un permiso de un rol: lo reciben todos sus usuarios. Los permisos solo suman. */
#[Fillable(['rol_id', 'agente_id', 'repositorio_id', 'ruta', 'nivel'])]
class RolePermission extends Model
{
    use BelongsToTenant, GrantsOneResource;

    protected $table = 'permisos_por_rol';
}
