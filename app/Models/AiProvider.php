<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * Un proveedor del catálogo de IA (global, el mismo para todos los tenants): con qué conector de
 * NeuronAI se llama, su modelo y su URL por defecto. Se gestiona con `php artisan ia:proveedores`.
 */
#[Fillable(['nombre', 'conector', 'modelo', 'url', 'requiere_url', 'habilitado'])]
class AiProvider extends Model
{
    // En la base central: el catálogo es el mismo para todas las empresas.
    use CentralConnection;

    protected $table = 'proveedores_ia';
    /** Los mismos valores por defecto que la base. */
    protected $attributes = ['requiere_url' => false, 'habilitado' => false];
    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['requiere_url' => 'boolean', 'habilitado' => 'boolean'];
    }
    /**
     * Los que el usuario puede elegir, en el orden del catálogo.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function enabled(Builder $query): void
    {
        $query->where('habilitado', true)->orderBy('id');
    }
    /** Si cada clave de este proveedor tiene que traer la URL de su servidor. */
    public function needsKeyUrl(): bool
    {
        return $this->requiere_url && ($this->url === null || $this->url === '');
    }
}
