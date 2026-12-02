<?php

namespace App\Models;

use Database\Factories\RepositoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** Un repositorio de la empresa. Se asigna entero; `ruta_raiz` es privada y nunca sale del backend. */
#[Fillable(['slug', 'github', 'ruta_raiz'])]
#[Hidden(['ruta_raiz'])]
class Repository extends Model
{
    /** @use HasFactory<RepositoryFactory> */
    use HasFactory;

    protected $table = 'repositorios';
}
