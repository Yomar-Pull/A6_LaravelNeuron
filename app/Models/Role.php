<?php

namespace App\Models;

use App\Services\Plans\PermissionCatalog;
use Database\Factories\RoleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use InvalidArgumentException;

/**
 * Un rol de la empresa: permisos y agentes. Se usa de dos formas, como en A5:
 * - en la empresa (`role_user`): vale en los repositorios del rol (`repository_role`), o en todos si
 *   `all_repositories`;
 * - en un repositorio (`repository_user`): el rol de una persona solo allí.
 */
#[Fillable(['name', 'label', 'description', 'all_repositories'])]
class Role extends Model
{
    /** @use HasFactory<RoleFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['all_repositories' => 'boolean'];
    }

    /** @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }

    /** @return BelongsToMany<Permission, $this> */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class)->withTimestamps();
    }

    /** @return BelongsToMany<Agent, $this> */
    public function agents(): BelongsToMany
    {
        return $this->belongsToMany(Agent::class)->withTimestamps();
    }

    /** @return BelongsToMany<Repository, $this> */
    public function repositories(): BelongsToMany
    {
        return $this->belongsToMany(Repository::class)->withTimestamps();
    }

    /** Agrega permisos al rol; uno que no está en PermissionCatalog es un error. */
    public function allow(string ...$names): static
    {
        if (array_diff($names, array_keys(PermissionCatalog::PERMISSIONS)) !== []) {
            throw new InvalidArgumentException('Ese permiso no existe.');
        }
        $this->permissions()->syncWithoutDetaching(Permission::query()->whereIn('name', $names)->pluck('id'));

        return $this;
    }
}
