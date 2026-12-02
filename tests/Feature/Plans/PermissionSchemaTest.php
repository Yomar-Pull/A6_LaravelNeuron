<?php

namespace Tests\Feature\Plans;

use App\Models\Agent;
use App\Models\Permission;
use App\Models\Repository;
use App\Models\Role;
use App\Models\User;
use App\Services\Plans\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** Las tablas de roles (T04, como A5). La base lo garantiza aunque el código tenga un error. */
class PermissionSchemaTest extends TestCase
{
    use InteractsWithTenants;

    private User $user;

    private Role $role;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enterTenant($this->createTenant('yomar'));
        $this->user = User::factory()->create();
        $this->role = Role::factory()->create();
    }

    public function test_a_new_tenant_has_every_permission_the_code_checks(): void
    {
        $this->assertEqualsCanonicalizing(array_keys(PermissionCatalog::PERMISSIONS), Permission::query()->pluck('name')->all());
    }

    public function test_a_permission_the_code_does_not_check_cannot_be_given(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->role->allow('repository.read', 'todo');
    }

    #[TestWith(['agents'])]
    #[TestWith(['repositories'])]
    #[TestWith(['users'])]
    public function test_a_role_never_repeats_what_it_gives(string $relation): void
    {
        $id = $this->role->{$relation}()->getRelated()::factory()->create()->id;
        $this->role->{$relation}()->attach($id);

        $this->expectException(QueryException::class);

        $this->role->{$relation}()->attach($id);
    }

    public function test_a_person_has_one_role_per_repository(): void
    {
        $repository = Repository::factory()->create();
        $this->user->repositories()->attach($repository, ['role_id' => $this->role->id]);

        $this->expectException(QueryException::class);

        $this->user->repositories()->attach($repository, ['role_id' => Role::factory()->create()->id]);
    }

    public function test_a_person_cannot_have_a_repository_without_a_role(): void
    {
        $this->expectException(QueryException::class);

        $this->user->repositories()->attach(Repository::factory()->create());
    }

    public function test_a_role_in_use_in_a_repository_cannot_be_deleted(): void
    {
        $this->user->repositories()->attach(Repository::factory()->create(), ['role_id' => $this->role->id]);

        $this->expectException(QueryException::class);

        $this->role->delete();
    }

    public function test_deleting_a_role_or_a_resource_leaves_no_orphans(): void
    {
        $repository = Repository::factory()->create();
        $this->role->allow('repository.read');
        $this->role->agents()->attach(Agent::factory()->create());
        $this->role->repositories()->attach($repository);
        $this->user->roles()->attach($this->role);
        $this->user->repositories()->attach($repository, ['role_id' => Role::factory()->create()->id]);

        $this->role->delete();
        $repository->delete();

        foreach (['permission_role', 'agent_role', 'repository_role', 'role_user', 'repository_user'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
    }

    #[TestWith(['agents'])]
    #[TestWith(['repositories'])]
    #[TestWith(['users'])]
    public function test_a_role_cannot_point_to_something_of_another_tenant(string $relation): void
    {
        $related = $this->role->{$relation}()->getRelated()::class;
        // Un id que existe en otra empresa y no en esta: se crean varios allí para que no coincida.
        $foreign = $this->createTenant('otro')->run(fn () => Collection::times(5, fn () => $related::factory()->create())->last()->id);

        $this->expectException(QueryException::class);

        $this->role->{$relation}()->attach($foreign);
    }
}
