<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Database\Factories\MemoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un dato que el usuario le pidió al agente recordar. Es solo de ese usuario, en su tenant
 * (BelongsToTenant); `repositorio` la ata a un repositorio de su catálogo, o es general si es null.
 */
#[Fillable(['repositorio', 'contenido', 'conversacion_id'])]
class Memory extends Model
{
    /** @use HasFactory<MemoryFactory> */
    use BelongsToTenant, HasFactory;

    protected $table = 'memorias';

    /** Las memorias de un usuario: las herramientas nunca miran las de otro. @param  Builder<self>  $query */
    #[Scope]
    protected function ofUser(Builder $query, int $userId): void
    {
        $query->where('user_id', $userId);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
