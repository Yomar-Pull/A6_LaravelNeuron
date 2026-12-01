<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una clave de IA de un usuario: un proveedor, una etiqueta y, para Ollama o APIs compatibles con
 * OpenAI, la URL del servidor. Cifrada en la base y nunca serializada; hacia afuera solo sale enmascarada.
 *
 * `invalida` no es asignable: la pone el agente cuando el proveedor la rechaza, y se quita al reemplazarla.
 */
#[Fillable(['proveedor', 'etiqueta', 'clave', 'url', 'habilitada'])]
#[Hidden(['clave'])]
class AiKey extends Model
{
    use BelongsToTenant;

    protected $table = 'claves_ia';
    /** Los mismos valores por defecto que la base, para que una clave recién creada ya los tenga. */
    protected $attributes = ['etiqueta' => 'Personal', 'habilitada' => true, 'invalida' => false];
    protected function casts(): array
    {
        return ['clave' => 'encrypted', 'habilitada' => 'boolean', 'invalida' => 'boolean'];
    }
    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
    /**
     * Las claves con las que el agente puede llamar al modelo, en el orden en que las prueba: habilitadas,
     * no rechazadas por su proveedor, de los proveedores activos, de la más antigua a la más nueva.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function usable(Builder $query): void
    {
        $query->where('habilitada', true)
            ->where('invalida', false)
            ->whereIn('proveedor', config('agent.providers.enabled'))
            ->orderBy('id');
    }
    /** El principio y el final de la clave, para que el usuario la reconozca sin exponerla. */
    public function masked(): string
    {
        $key = (string) $this->clave;

        return strlen($key) <= 12 ? '…'.substr($key, -4) : substr($key, 0, 7).'…'.substr($key, -4);
    }
}
