<?php

namespace Tests\Feature\Plans;

use App\Models\Agent;
use App\Models\Repository;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserPermission;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * T04: `permisos_por_rol` y `permisos_por_usuario` dan UN recurso (agente o repositorio) a UN titular.
 * La base lo garantiza aunque el código tenga un error.
 */
class PermissionSchemaTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Role $role;

    protected function setUp(): void
    {
        parent::setUp();
        $tenant = Tenant::factory()->create();
        app(TenantContext::class)->set($tenant);
        $this->user = User::factory()->for($tenant)->create();
        $this->role = Role::factory()->create();
    }

    public function test_a_permission_gives_one_resource_to_one_holder(): void
    {
        RolePermission::create(['rol_id' => $this->role->id, 'agente_id' => Agent::factory()->create()->id]);
        UserPermission::create(['user_id' => $this->user->id, 'repositorio_id' => Repository::factory()->create()->id]);

        $this->assertSame([1, 1], [RolePermission::query()->count(), UserPermission::query()->count()]);
        // Sin decir el nivel, un repositorio se da solo para leer.
        $this->assertSame('leer', UserPermission::query()->sole()->nivel);
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function invalidRows(): iterable
    {
        yield 'sin titular' => [['agente_id' => 'agent']];
        yield 'dos recursos' => [['user_id' => 'user', 'agente_id' => 'agent', 'repositorio_id' => 'repository', 'nivel' => 'leer']];
        yield 'sin recurso' => [['user_id' => 'user']];
        yield 'un agente con nivel' => [['user_id' => 'user', 'agente_id' => 'agent', 'nivel' => 'leer']];
        yield 'un agente con carpeta' => [['user_id' => 'user', 'agente_id' => 'agent', 'ruta' => 'src']];
        yield 'un nivel que no existe' => [['user_id' => 'user', 'repositorio_id' => 'repository', 'nivel' => 'todo']];
    }

    /** @param  array<string, string>  $row  columna => qué id poner, o el valor */
    #[DataProvider('invalidRows')]
    public function test_the_database_rejects_an_incomplete_or_mixed_row(array $row): void
    {
        $ids = ['user' => $this->user->id, 'agent' => Agent::factory()->create()->id, 'repository' => Repository::factory()->create()->id];

        $this->expectException(QueryException::class);

        UserPermission::create(array_map(fn (string $key) => $ids[$key] ?? $key, $row));
    }

    public function test_the_same_permission_cannot_be_given_twice(): void
    {
        $agent = Agent::factory()->create();
        UserPermission::create(['user_id' => $this->user->id, 'agente_id' => $agent->id]);

        $this->expectException(QueryException::class);

        UserPermission::create(['user_id' => $this->user->id, 'agente_id' => $agent->id]);
    }

    public function test_a_permission_cannot_point_to_a_resource_of_another_tenant(): void
    {
        $foreign = $this->inAnotherTenant(fn () => Agent::factory()->create());

        $this->expectException(QueryException::class);

        RolePermission::create(['rol_id' => $this->role->id, 'agente_id' => $foreign->id]);
    }

    public function test_deleting_a_role_or_a_resource_leaves_no_orphan_permissions(): void
    {
        $repository = Repository::factory()->create();
        RolePermission::create(['rol_id' => $this->role->id, 'agente_id' => Agent::factory()->create()->id]);
        UserPermission::create(['user_id' => $this->user->id, 'repositorio_id' => $repository->id]);

        $this->role->delete();
        $repository->delete();

        $this->assertSame([0, 0], [RolePermission::query()->count(), UserPermission::query()->count()]);
    }

    public function test_a_user_can_have_several_roles_but_only_of_their_tenant(): void
    {
        $other = Role::factory()->create();
        $this->user->roles()->attach([$this->role->id, $other->id]);
        $this->assertEqualsCanonicalizing([$this->role->id, $other->id], $this->user->roles()->pluck('roles.id')->all());

        $foreign = $this->inAnotherTenant(fn () => Role::factory()->create());
        $this->expectException(QueryException::class);
        $this->user->roles()->attach($foreign->id);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $create
     * @return T creado en otro tenant; el contexto vuelve al del test
     */
    private function inAnotherTenant(callable $create): mixed
    {
        $context = app(TenantContext::class);
        $mine = $context->tenant();
        $context->set(Tenant::factory()->create());

        try {
            return $create();
        } finally {
            $context->set($mine);
        }
    }
}
