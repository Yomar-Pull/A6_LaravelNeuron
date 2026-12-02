<?php

namespace App\Services\Plans;

use App\Models\Agent;
use App\Models\Repository;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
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
            ->whereIn('id', $this->granted($userId, ['agente_id']))
            ->orderBy('slug')
            ->pluck('descripcion', 'slug');

        $repositories = Repository::query()
            ->joinSub($this->granted($userId, ['repositorio_id', 'ruta', 'nivel']), 'permiso', 'permiso.repositorio_id', '=', 'repositorios.id')
            ->orderBy('slug')
            ->orderBy('ruta')
            ->orderBy('nivel')
            ->get(['slug', 'ruta', 'nivel'])
            ->groupBy('slug')
            ->map(fn (Collection $grants) => $grants->map(fn (Repository $grant) => ['ruta' => $grant->ruta, 'nivel' => $grant->nivel])->values()->all());

        return new Catalog($agents->all(), $repositories->all());
    }

    /**
     * Los permisos directos unidos a los de sus roles; UNION quita los repetidos.
     *
     * @param  non-empty-list<string>  $columns  la primera es el recurso
     */
    private function granted(int $userId, array $columns): Builder
    {
        $roles = DB::table('rol_usuarios')
            ->select('rol_id')
            ->where('user_id', $userId);
        $byRole = DB::table('permisos_por_rol')->select($columns)
            ->whereNotNull($columns[0])->whereIn('rol_id', $roles);

        return DB::table('permisos_por_usuario')->select($columns)
            ->whereNotNull($columns[0])->where('user_id', $userId)
            ->union($byRole);
    }
}
