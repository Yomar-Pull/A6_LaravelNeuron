<?php

namespace App\Permissions;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Lo que el usuario puede en cada repositorio. Es la suma de tres vías, como en A5:
 * 1. su rol en ese repositorio (`repository_user`);
 * 2. sus roles de la empresa asignados a ese repositorio (`role_user` + `repository_role`);
 * 3. sus roles de la empresa que valen en todos (`roles.all_repositories`).
 *
 * Se lee en cada llamada, sin caché, así que quitar un permiso aplica en la llamada siguiente. Son
 * siempre tres consultas (el usuario, sus permisos y sus agentes), tenga los roles que tenga.
 *
 * Un usuario suspendido, o de una empresa suspendida, no tiene nada, tenga los roles que tenga.
 */
final class UserCatalog
{
    public function for(int $userId): Catalog
    {
        if (! User::query()->find($userId)?->isActive()) {
            return new Catalog([], []);
        }
        $access = [];
        $permissions = DB::query()->fromSub($this->rolesByRepository($userId), 'acceso')
            ->join('repositorios', 'repositorios.id', '=', 'acceso.repository_id')
            ->join('permission_role', 'permission_role.role_id', '=', 'acceso.role_id')
            ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->distinct()->orderBy('repositorios.slug')->orderBy('permissions.name')
            ->get(['repositorios.slug as repository', 'permissions.name as permission']);
        foreach ($permissions as $row) {
            $access[$row->repository]['permissions'][] = $row->permission;
        }
        // Sin `repository.read` el repositorio no existe para el usuario.
        $access = array_filter($access, fn (array $repository) => in_array(PermissionCatalog::READ, $repository['permissions'], true));
        $access = array_map(fn (array $repository) => [...$repository, 'agents' => []], $access);

        $agents = [];
        $agentRows = DB::query()->fromSub($this->rolesByRepository($userId), 'acceso')
            ->join('repositorios', 'repositorios.id', '=', 'acceso.repository_id')
            ->join('agent_role', 'agent_role.role_id', '=', 'acceso.role_id')
            ->join('agentes', 'agentes.id', '=', 'agent_role.agent_id')
            ->distinct()->orderBy('agentes.slug')->orderBy('repositorios.slug')
            ->get(['repositorios.slug as repository', 'agentes.slug as agent', 'agentes.descripcion as description']);
        foreach ($agentRows as $row) {
            if (isset($access[$row->repository])) {
                $access[$row->repository]['agents'][] = $row->agent;
                $agents[$row->agent] = $row->description;
            }
        }

        return new Catalog($agents, $access);
    }

    /** Cada repositorio con los roles que le dan algo al usuario en él. */
    private function rolesByRepository(int $userId): Builder
    {
        $assigned = DB::table('repository_role')
            ->join('role_user', 'role_user.role_id', '=', 'repository_role.role_id')
            ->where('role_user.user_id', $userId)
            ->select('repository_role.repository_id', 'repository_role.role_id');
        $everywhere = DB::table('role_user')
            ->join('roles', 'roles.id', '=', 'role_user.role_id')
            ->crossJoin('repositorios')
            ->where('role_user.user_id', $userId)
            ->where('roles.all_repositories', true)
            ->select('repositorios.id', 'roles.id');

        return DB::table('repository_user')
            ->where('user_id', $userId)
            ->select('repository_id', 'role_id')
            ->union($assigned)
            ->union($everywhere);
    }
}
