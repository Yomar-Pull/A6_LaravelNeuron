<?php

namespace App\Models;

use App\Enums\TenantStatus;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Organización. Sus usuarios entran por /api/v1/tenants/{slug}/…; un tenant se suspende, no se borra.
 * `estado` decide el acceso, así que no es asignable en masa: se cambia de forma explícita.
 */
#[Fillable(['slug', 'nombre'])]
class Tenant extends Model
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory, HasUlids;

    /** Igual que el valor por defecto de la base, para que un tenant recién creado ya lo tenga. */
    protected $attributes = ['estado' => 'activo'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['estado' => TenantStatus::class];
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
