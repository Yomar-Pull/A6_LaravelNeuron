<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\GrantsOneResource;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Un permiso de una persona, además de los de sus roles. Los permisos solo suman. */
#[Fillable(['user_id', 'agente_id', 'repositorio_id', 'ruta', 'nivel'])]
class UserPermission extends Model
{
    use BelongsToTenant, GrantsOneResource;

    protected $table = 'permisos_por_usuario';
}
