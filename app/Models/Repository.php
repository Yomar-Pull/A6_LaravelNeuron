<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Database\Factories\RepositoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** Un repositorio del tenant. Se asigna entero; `ruta_raiz` es privada y nunca sale del backend. */
#[Fillable(['slug', 'github', 'ruta_raiz'])]
#[Hidden(['ruta_raiz'])]
class Repository extends Model
{
    /** @use HasFactory<RepositoryFactory> */
    use BelongsToTenant, HasFactory;

    protected $table = 'repositorios';
}
