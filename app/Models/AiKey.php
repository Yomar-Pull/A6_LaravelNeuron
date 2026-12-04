<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una clave de IA de un usuario: un proveedor del catálogo (proveedores_ia), una etiqueta y,
 * opcionalmente, su propio modelo y la URL de su servidor (si el proveedor la requiere). Cifrada en la
 * base y nunca serializada; hacia afuera solo sale enmascarada.
 *
 * `invalida` no es asignable: la pone el agente cuando el proveedor la rechaza, y se quita al reemplazarla.
 */
#[Fillable(['proveedor', 'etiqueta', 'clave', 'url', 'modelo', 'habilitada'])]
#[Hidden(['clave'])]
class AiKey extends Model
{
    /** La etiqueta de una clave a la que el usuario no le puso nombre. */
    public const DEFAULT_LABEL = 'Personal';
    protected $table = 'claves_ia';
    /** Los mismos valores por defecto que la base, para que una clave recién creada ya los tenga. */
    protected $attributes = ['etiqueta' => self::DEFAULT_LABEL, 'habilitada' => true, 'invalida' => false];
    protected function casts(): array
    {
        return ['clave' => 'encrypted', 'habilitada' => 'boolean', 'invalida' => 'boolean'];
    }
    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
    /** @return BelongsTo<AiProvider, $this> */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(AiProvider::class, 'proveedor', 'nombre');
    }
    /**
     * Las claves con las que el agente puede llamar al modelo, en el orden en que las prueba: habilitadas,
     * no rechazadas por su proveedor, de proveedores habilitados en el catálogo, de la más antigua a la
     * más nueva.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function usable(Builder $query): void
    {
        $query->where('habilitada', true)
            ->where('invalida', false)
            // El catálogo está en la base central: no se puede unir con la de la empresa.
            ->whereIn('proveedor', AiProvider::query()->enabled()->pluck('nombre'))
            ->orderBy('id');
    }
    /** El principio y el final de la clave, para que el usuario la reconozca sin exponerla. */
    public function masked(): string
    {
        $key = (string) $this->clave;

        return strlen($key) <= 12 ? '…'.substr($key, -4) : substr($key, 0, 7).'…'.substr($key, -4);
    }
}
