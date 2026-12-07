<?php

namespace Tests\Feature\Plans;

use App\Models\Agent;
use App\Models\Repository;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Permissions\Catalog;
use App\Permissions\PermissionCatalog;
use App\Permissions\UserCatalog;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * T04: lo que un usuario puede delegar es la suma de sus roles en la empresa y en cada repositorio,
 * leído en cada llamada. Con los datos del seeder: demo tiene el rol dev (coder, api); luis además
 * tiene ese rol en el repo web; nadie tiene el agente revisor.
 */
class UserCatalogTest extends TestCase
{
    use InteractsWithTenants;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndEnterYomar();
    }

    public function test_a_user_gets_the_permissions_of_their_roles(): void
    {
        $catalog = $this->catalogOf('demo@example.com');

        $this->assertSame(['coder'], $catalog->agentSlugs());
        $this->assertSame(['api'], $catalog->repositorySlugs());
    }

    public function test_a_role_in_one_repository_adds_to_those_of_the_company(): void
    {
        $catalog = $this->catalogOf('luis@example.com');

        $this->assertSame(['coder'], $catalog->agentSlugs());
        $this->assertSame(['api', 'web'], $catalog->repositorySlugs());
        $this->assertFalse($catalog->hasAgentIn('api', 'revisor'));
    }

    public function test_a_user_without_company_roles_gets_only_their_repositories(): void
    {
        $user = User::factory()->create();
        $role = Role::factory()->create()->allow('repository.read');
        $role->agents()->attach(Agent::query()->where('slug', 'revisor')->value('id'));
        $user->repositories()->attach(Repository::query()->where('slug', 'web')->value('id'), ['role_id' => $role->id]);

        $catalog = app(UserCatalog::class)->for($user->id);

        $this->assertSame(['revisor'], $catalog->agentSlugs());
        $this->assertSame(['web'], $catalog->repositorySlugs());
    }

    public function test_a_revoked_permission_no_longer_counts_on_the_next_call(): void
    {
        $this->assertTrue($this->catalogOf('luis@example.com')->hasRepository('web'));

        User::query()->where('email', 'luis@example.com')->sole()->repositories()->detach();

        $this->assertFalse($this->catalogOf('luis@example.com')->hasRepository('web'));
    }

    public function test_the_permissions_of_another_tenant_do_not_count(): void
    {
        $luisId = User::query()->where('email', 'luis@example.com')->value('id');

        // En la otra empresa, un usuario con el mismo id que luis no tiene nada.
        Tenant::query()->findOrFail('otro-tenant')->run(function () use ($luisId) {
            User::query()->find($luisId) ?? User::factory()->create(['id' => $luisId]);
            $catalog = app(UserCatalog::class)->for($luisId);
            $this->assertSame([[], []], [$catalog->agentSlugs(), $catalog->repositorySlugs()]);
        });
    }

    #[TestWith(['usuario'])]
    #[TestWith(['empresa'])]
    public function test_a_suspended_user_or_company_has_nothing_whatever_their_roles(string $suspended): void
    {
        $luis = User::query()->where('email', 'luis@example.com')->sole();
        $owner = $suspended === 'usuario' ? $luis : tenant();
        $owner->forceFill(['estado' => 'suspendido'])->save();

        $catalog = app(UserCatalog::class)->for($luis->id);

        $this->assertSame([[], []], [$catalog->agentSlugs(), $catalog->repositorySlugs()]);
        $this->assertFalse($catalog->allows('api', 'leer'));
    }
    public function test_the_number_of_queries_does_not_grow_with_the_roles(): void
    {
        $luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        foreach (Role::factory()->count(5)->create() as $role) {
            $luis->roles()->attach($role);
            $role->allow(...array_keys(PermissionCatalog::PERMISSIONS));
            $role->repositories()->attach(Repository::query()->pluck('id'));
            $role->agents()->attach(Agent::factory()->create());
        }

        DB::enableQueryLog();
        $catalog = app(UserCatalog::class)->for($luis->id);

        $this->assertCount(6, $catalog->agentSlugs());
        // El usuario (para saber si está activo), sus permisos y sus agentes.
        $this->assertCount(3, DB::getQueryLog());
    }

    public function test_the_api_shows_the_catalog_without_private_data(): void
    {
        Passport::actingAs(User::query()->where('email', 'luis@example.com')->firstOrFail());

        $response = $this->getJson('/api/me/catalog')
            ->assertOk()
            ->assertJsonPath('data.agents.0.id', 'coder')
            ->assertJsonPath('data.repositories', [['id' => 'api'], ['id' => 'web']]);

        $this->assertStringNotContainsString('/repos/', $response->getContent());
        $this->assertStringNotContainsString('yomar/api', $response->getContent());
    }

    private function catalogOf(string $email): Catalog
    {
        return app(UserCatalog::class)->for(User::query()->where('email', $email)->value('id'));
    }
}
