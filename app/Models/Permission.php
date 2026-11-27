<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Da UN recurso (un agente o un repositorio) a UN titular (un rol o un usuario). La base exige
 * exactamente uno de cada lado, del mismo tenant y sin repetir. Los permisos solo suman.
 */
#[Fillable(['rol_id', 'user_id', 'agente_id', 'repositorio_id'])]
class Permission extends Model
{
    use BelongsToTenant;

    protected $table = 'permisos';
}
