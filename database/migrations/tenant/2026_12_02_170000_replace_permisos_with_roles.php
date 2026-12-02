<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Los roles de A5: un rol tiene permisos (`permission_role`), agentes (`agent_role`) y repositorios
 * (`repository_role`), y una persona lo tiene en la empresa (`role_user`) o en un repositorio
 * (`repository_user`).
 *
 * Cada persona conserva los agentes y el nivel que tenía en cada repositorio, y nadie gana acceso. Un
 * permiso de una sola carpeta no cabe en este modelo y se pierde: nunca se amplía a todo el repositorio.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'repository.read' => 'Ver el repositorio',
        'repository.write' => 'Modificar el repositorio',
        'plan.create' => 'Proponer planes',
        'plan.approve' => 'Aprobar planes',
    ];

    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->renameColumn('slug', 'name');
            $table->renameColumn('nombre', 'label');
            $table->text('description')->nullable();
            $table->boolean('all_repositories')->default(false);
        });
        Schema::rename('rol_usuarios', 'role_user');
        Schema::table('role_user', fn (Blueprint $table) => $table->renameColumn('rol_id', 'role_id'));

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('label');
            $table->text('description')->nullable();
            $table->timestamps();
        });
        $this->createPivot('permission_role', 'permission_id', 'permissions');
        $this->createPivot('agent_role', 'agent_id', 'agentes');
        $this->createPivot('repository_role', 'repository_id', 'repositorios');
        Schema::create('repository_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repository_id')->constrained('repositorios')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Un rol en uso no se puede borrar.
            $table->foreignId('role_id')->constrained()->restrictOnDelete();
            $table->timestamps();

            $table->unique(['repository_id', 'user_id']);
            $table->index('user_id');
        });

        foreach (self::PERMISSIONS as $name => $label) {
            DB::table('permissions')->insert(['name' => $name, 'label' => $label, ...$this->now()]);
        }
        $this->copyAccess();

        Schema::drop('permisos_por_rol');
        Schema::drop('permisos_por_usuario');
    }

    /** Los agentes por repositorio no caben en las tablas anteriores: volver ampliaría el acceso de alguien. */
    public function down(): void
    {
        throw new RuntimeException('Esta migración no se revierte: restaura una copia de la base anterior.');
    }

    private function createPivot(string $table, string $column, string $references): void
    {
        Schema::create($table, function (Blueprint $blueprint) use ($column, $references) {
            $blueprint->id();
            $blueprint->foreignId($column)->constrained($references)->cascadeOnDelete();
            $blueprint->foreignId('role_id')->constrained()->cascadeOnDelete();
            $blueprint->timestamps();

            $blueprint->unique([$column, 'role_id']);
            $blueprint->index('role_id');
        });
    }

    private function copyAccess(): void
    {
        $byRole = DB::table('permisos_por_rol')->where('ruta', '')->get()->groupBy('rol_id');
        $byUser = DB::table('permisos_por_usuario')->where('ruta', '')->get()->groupBy('user_id');
        $rolesOf = DB::table('role_user')->get()->groupBy('user_id')->map(fn (Collection $rows) => $rows->pluck('role_id')->all());

        $roles = [];
        foreach (DB::table('roles')->pluck('id') as $roleId) {
            [$agents, $repositories] = $this->access($byRole->get($roleId, collect()));
            // Con niveles distintos, el rol queda en el menor; quien tenía más lo recibe en `repository_user`.
            $write = $repositories !== [] && ! in_array(false, $repositories, true);
            $this->fill($roleId, $agents, $write);
            foreach (array_keys($repositories) as $repositoryId) {
                DB::table('repository_role')->insert(['repository_id' => $repositoryId, 'role_id' => $roleId, ...$this->now()]);
            }
            $roles[$roleId] = ['agents' => $agents, 'write' => $write, 'repositories' => array_keys($repositories)];
        }

        $created = [];
        foreach (DB::table('users')->orderBy('id')->pluck('id') as $userId) {
            $ownRoles = $rolesOf->get($userId, []);
            $grants = $byUser->get($userId, collect());
            foreach ($ownRoles as $roleId) {
                $grants = $grants->concat($byRole->get($roleId, collect()));
            }
            [$agents, $repositories] = $this->access($grants);
            foreach ($repositories as $repositoryId => $write) {
                $applied = array_filter(array_intersect_key($roles, array_flip($ownRoles)), fn (array $role) => in_array($repositoryId, $role['repositories'], true));
                $hasAgents = array_unique(array_merge([], ...array_column($applied, 'agents')));
                sort($hasAgents);
                if ($applied !== [] && $hasAgents === $agents && in_array(true, array_column($applied, 'write'), true) === $write) {
                    continue;
                }
                $roleId = array_find($ownRoles, fn (int $id) => $roles[$id]['agents'] === $agents && $roles[$id]['write'] === $write)
                    ?? $created[json_encode([$agents, $write])] ??= $this->createRole($agents, $write);
                DB::table('repository_user')->insert(['repository_id' => $repositoryId, 'user_id' => $userId, 'role_id' => $roleId, ...$this->now()]);
            }
        }
    }

    /**
     * @param  Collection<int, stdClass>  $grants
     * @return array{list<int>, array<int, bool>} los agentes, y cada repositorio con si puede escribir
     */
    private function access(Collection $grants): array
    {
        $agents = $grants->pluck('agente_id')->filter()->unique()->sort()->values()->all();
        $repositories = [];
        foreach ($grants->whereNotNull('repositorio_id') as $grant) {
            $repositories[$grant->repositorio_id] = ($repositories[$grant->repositorio_id] ?? false) || $grant->nivel === 'escribir';
        }

        return [$agents, $repositories];
    }

    /** @param  list<int>  $agents */
    private function createRole(array $agents, bool $write): int
    {
        $slugs = DB::table('agentes')->whereIn('id', $agents)->orderBy('slug')->pluck('slug')->implode(' + ') ?: 'sin agentes';
        $number = 1;
        while (DB::table('roles')->where('name', "acceso_{$number}")->exists()) {
            $number++;
        }
        $roleId = DB::table('roles')->insertGetId([
            'name' => "acceso_{$number}",
            'label' => mb_substr("{$slugs} (".($write ? 'escribir' : 'leer').')', 0, 255),
            'description' => 'Creado al pasar los permisos de cada persona a roles.',
            ...$this->now(),
        ]);
        $this->fill($roleId, $agents, $write);

        return $roleId;
    }

    /** @param  list<int>  $agents */
    private function fill(int $roleId, array $agents, bool $write): void
    {
        foreach ($agents as $agentId) {
            DB::table('agent_role')->insert(['agent_id' => $agentId, 'role_id' => $roleId, ...$this->now()]);
        }
        // Hasta ahora cualquiera podía proponer y aprobar sus planes.
        $names = array_diff(array_keys(self::PERMISSIONS), $write ? [] : ['repository.write']);
        foreach (DB::table('permissions')->whereIn('name', $names)->pluck('id') as $permissionId) {
            DB::table('permission_role')->insert(['permission_id' => $permissionId, 'role_id' => $roleId, ...$this->now()]);
        }
    }

    /** @return array{created_at: mixed, updated_at: mixed} */
    private function now(): array
    {
        return ['created_at' => now(), 'updated_at' => now()];
    }
};
