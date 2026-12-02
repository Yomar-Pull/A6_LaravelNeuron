<?php

namespace App\Services\Plans;

use App\Models\Agent;
use App\Models\Permission;
use App\Models\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Los permisos vigentes del usuario: la suma de los que tiene directo y los de todos sus roles.
 *
 * Se lee en cada llamada, sin caché, así que quitar un permiso aplica en la llamada siguiente. Son
 * siempre dos consultas (agentes y repositorios), tenga el usuario los roles que tenga.
 */
final class PlanCatalog
{
    public function for(int $userId): Catalog
    {
        $agents = Agent::query()
            ->whereIn('id', $this->granted($userId, 'agente_id'))
            ->orderBy('slug')
            ->pluck('descripcion', 'slug');

        $repositories = Repository::query()
            ->whereIn('id', $this->granted($userId, 'repositorio_id'))
            ->orderBy('slug')
            ->pluck('slug');

        return new Catalog($agents->all(), $repositories->all());
    }

    /** @return Builder<Permission> ids del recurso que le dan al usuario él mismo o sus roles */
    private function granted(int $userId, string $column): Builder
    {
        $roles = DB::table('rol_usuarios')
            ->select('rol_id')
            ->where('user_id', $userId);

        return Permission::query()
            ->select($column)
            ->whereNotNull($column)
            ->where(fn (Builder $holder) => $holder
                ->where('user_id', $userId)
                ->orWhereIn('rol_id', $roles));
    }
}
