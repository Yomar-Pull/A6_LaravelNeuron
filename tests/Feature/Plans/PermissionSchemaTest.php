<?php

namespace Tests\Feature\Plans;

use App\Models\Agent;
use App\Models\Permission;
use App\Models\Repository;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * T04: la tabla central `permisos` da UN recurso (agente o repositorio) a UN titular (rol o usuario).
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
        Permission::create(['rol_id' => $this->role->id, 'agente_id' => Agent::factory()->create()->id]);
        Permission::create(['user_id' => $this->user->id, 'repositorio_id' => Repository::factory()->create()->id]);

        $this->assertSame(2, Permission::query()->count());
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function invalidRows(): iterable
    {
        yield 'dos titulares' => [['rol_id' => 'role', 'user_id' => 'user', 'agente_id' => 'agent']];
        yield 'sin titular' => [['agente_id' => 'agent']];
        yield 'dos recursos' => [['rol_id' => 'role', 'agente_id' => 'agent', 'repositorio_id' => 'repository']];
        yield 'sin recurso' => [['rol_id' => 'role']];
    }

    /** @param  array<string, string>  $row  columna => qué id poner */
    #[DataProvider('invalidRows')]
    public function test_the_database_rejects_a_row_without_exactly_one_holder_and_one_resource(array $row): void
    {
        $ids = ['role' => $this->role->id, 'user' => $this->user->id, 'agent' => Agent::factory()->create()->id, 'repository' => Repository::factory()->create()->id];

        $this->expectException(QueryException::class);

        Permission::create(array_map(fn (string $key) => $ids[$key], $row));
    }

    public function test_the_same_permission_cannot_be_given_twice(): void
    {
        $agent = Agent::factory()->create();
        Permission::create(['user_id' => $this->user->id, 'agente_id' => $agent->id]);

        $this->expectException(QueryException::class);

        Permission::create(['user_id' => $this->user->id, 'agente_id' => $agent->id]);
    }

    public function test_a_permission_cannot_point_to_a_resource_of_another_tenant(): void
    {
        $foreign = $this->inAnotherTenant(fn () => Agent::factory()->create());

        $this->expectException(QueryException::class);

        Permission::create(['rol_id' => $this->role->id, 'agente_id' => $foreign->id]);
    }

    public function test_deleting_a_role_or_a_resource_leaves_no_orphan_permissions(): void
    {
        $repository = Repository::factory()->create();
        Permission::create(['rol_id' => $this->role->id, 'agente_id' => Agent::factory()->create()->id]);
        Permission::create(['user_id' => $this->user->id, 'repositorio_id' => $repository->id]);

        $this->role->delete();
        $repository->delete();

        $this->assertSame(0, Permission::query()->count());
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
