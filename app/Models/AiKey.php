<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** La clave de IA de un usuario para un proveedor. Cifrada en la base y nunca serializada. */
#[Fillable(['proveedor', 'clave'])]
#[Hidden(['clave'])]
class AiKey extends Model
{
    use BelongsToTenant;

    protected $table = 'claves_ia';
    protected function casts(): array
    {
        return ['clave' => 'encrypted'];
    }
    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
