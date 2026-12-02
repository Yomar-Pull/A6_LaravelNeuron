<?php

namespace Tests\Feature\Plans;

use App\Models\User;
use App\Services\Plans\PermissionCatalog;
use App\Services\Plans\PlanCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** El paso de los permisos anteriores a los roles: nadie pierde ni gana acceso, salvo el de una sola carpeta, que se pierde. */
class RoleMigrationTest extends TestCase
{
    use InteractsWithTenants;

    private const FILE = '2026_12_02_170000_replace_permisos_with_roles.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->enterTenant($this->createTenant('yomar'));
        // La base de la empresa como estaba antes de esta migración.
        Schema::dropAllTables();
        foreach (glob(database_path('migrations/tenant/*.php')) as $file) {
            if (basename($file) < self::FILE) {
                (require $file)->up();
            }
        }
        foreach (['coder', 'revisor'] as $slug) {
            DB::table('agentes')->insert(['slug' => $slug]);
        }
        foreach (['api', 'web', 'docs'] as $slug) {
            DB::table('repositorios')->insert(['slug' => $slug, 'github' => $slug, 'ruta_raiz' => "/{$slug}"]);
        }
        foreach (['dev', 'mixto', 'lector'] as $slug) {
            DB::table('roles')->insert(['slug' => $slug, 'nombre' => $slug]);
        }
    }

    public function test_everyone_keeps_exactly_the_access_they_had(): void
    {
        $this->role('dev', ['coder'], ['api' => 'escribir']);
        $this->role('mixto', ['coder'], ['api' => 'leer', 'web' => 'escribir']);
        $this->role('lector', [], ['docs' => 'leer']);
        $people = [
            'solo el rol' => $this->person(['dev']),
            'rol y repositorio directo' => $this->person(['dev'], [], ['web' => 'escribir']),
            'rol, agente y repositorio directos' => $this->person(['dev'], ['revisor'], ['web' => 'escribir']),
            'un rol con niveles distintos' => $this->person(['mixto']),
            'tres roles' => $this->person(['dev', 'mixto', 'lector']),
            'rol de escribir y directo de leer' => $this->person(['dev'], [], ['api' => 'leer', 'docs' => 'leer']),
            'todo directo' => $this->person([], ['revisor'], ['docs' => 'leer', 'web' => 'escribir']),
            'un agente sin repositorios' => $this->person([], ['revisor']),
            'repositorio sin agentes' => $this->person([], [], ['web' => 'leer']),
            'nada' => $this->person([]),
        ];
        $before = array_map($this->oldAccess(...), $people);

        $this->migrateToRoles();

        foreach ($people as $case => $userId) {
            $this->assertSame($before[$case], $this->newAccess($userId), $case);
        }
        // Quien ya tenía un rol igual lo usa en el repositorio directo, sin crear otro.
        $direct = DB::table('repository_user')->where('user_id', $people['rol y repositorio directo'])->sole();
        $this->assertSame('dev', DB::table('roles')->where('id', $direct->role_id)->value('name'));
        $this->assertFalse(Schema::hasTable('permisos_por_rol') || Schema::hasTable('permisos_por_usuario') || Schema::hasTable('rol_usuarios'));
    }

    public function test_a_folder_permission_is_lost_and_never_widened_to_the_whole_repository(): void
    {
        $this->role('dev', ['coder'], ['api' => 'leer']);
        $user = $this->person(['dev']);
        foreach ([['api', 'escribir'], ['web', 'leer']] as [$repository, $level]) {
            DB::table('permisos_por_usuario')->insert(['user_id' => $user, 'repositorio_id' => $this->id('repositorios', $repository), 'ruta' => 'src', 'nivel' => $level]);
        }

        $this->migrateToRoles();

        $this->assertSame(['api' => ['write' => false, 'agents' => ['coder']]], $this->newAccess($user));
    }

    public function test_it_refuses_to_go_back_because_the_old_tables_would_widen_access(): void
    {
        $this->migrateToRoles();
        $this->expectException(RuntimeException::class);

        (require database_path('migrations/tenant/'.self::FILE))->down();
    }

    private function migrateToRoles(): void
    {
        (require database_path('migrations/tenant/'.self::FILE))->up();
    }

    /**
     * @param  list<string>  $agents
     * @param  array<string, string>  $repositories
     */
    private function role(string $slug, array $agents, array $repositories): void
    {
        $this->grant('permisos_por_rol', ['rol_id' => DB::table('roles')->where('slug', $slug)->value('id')], $agents, $repositories);
    }

    /**
     * @param  list<string>  $roles
     * @param  list<string>  $agents
     * @param  array<string, string>  $repositories
     */
    private function person(array $roles, array $agents = [], array $repositories = []): int
    {
        $userId = User::factory()->create()->id;
        foreach ($roles as $role) {
            DB::table('rol_usuarios')->insert(['rol_id' => $this->id('roles', $role), 'user_id' => $userId]);
        }
        $this->grant('permisos_por_usuario', ['user_id' => $userId], $agents, $repositories);

        return $userId;
    }

    /**
     * @param  array<string, int>  $holder
     * @param  list<string>  $agents
     * @param  array<string, string>  $repositories
     */
    private function grant(string $table, array $holder, array $agents, array $repositories): void
    {
        foreach ($agents as $agent) {
            DB::table($table)->insert([...$holder, 'agente_id' => $this->id('agentes', $agent)]);
        }
        foreach ($repositories as $repository => $level) {
            DB::table($table)->insert([...$holder, 'repositorio_id' => $this->id('repositorios', $repository), 'nivel' => $level]);
        }
    }

    private function id(string $table, string $slug): int
    {
        return DB::table($table)->where('slug', $slug)->value('id');
    }

    /** @return array<string, array{write: bool, agents: list<string>}> con las reglas anteriores: cada agente en cada repositorio */
    private function oldAccess(int $userId): array
    {
        $roles = DB::table('rol_usuarios')->where('user_id', $userId)->pluck('rol_id');
        $grants = DB::table('permisos_por_usuario')->where('user_id', $userId)->get()
            ->concat(DB::table('permisos_por_rol')->whereIn('rol_id', $roles)->get());
        $agents = DB::table('agentes')->whereIn('id', $grants->pluck('agente_id')->filter())->orderBy('slug')->pluck('slug')->all();

        return DB::table('repositorios')->whereIn('id', $grants->pluck('repositorio_id')->filter())->orderBy('slug')->get()
            ->mapWithKeys(fn (object $repository) => [$repository->slug => [
                'write' => $grants->where('repositorio_id', $repository->id)->contains('nivel', 'escribir'),
                'agents' => $agents,
            ]])->all();
    }

    /** @return array<string, array{write: bool, agents: list<string>}> */
    private function newAccess(int $userId): array
    {
        $catalog = app(PlanCatalog::class)->for($userId);
        $access = [];
        foreach ($catalog->repositorySlugs() as $slug) {
            $this->assertTrue($catalog->can($slug, PermissionCatalog::CREATE_PLAN) && $catalog->can($slug, PermissionCatalog::APPROVE_PLAN));
            $access[$slug] = [
                'write' => $catalog->allows($slug, 'escribir'),
                'agents' => array_values(array_filter(['coder', 'revisor'], fn (string $agent) => $catalog->hasAgentIn($slug, $agent))),
            ];
        }

        return $access;
    }
}
