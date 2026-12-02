<?php

namespace Tests\Feature\Plans;

use App\Models\Agent;
use App\Models\Repository;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserPermission;
use App\Services\Plans\Catalog;
use App\Services\Plans\PlanCatalog;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * T04: lo que un usuario puede delegar es la suma de sus permisos directos y los de todos sus roles,
 * leído en cada llamada. Con los datos del seeder: demo tiene el rol dev (coder, api); luis además
 * tiene el repo web directo; nadie tiene el agente revisor.
 */
class PlanCatalogTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $yomar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->yomar = Tenant::query()->where('slug', 'yomar')->firstOrFail();
        app(TenantContext::class)->set($this->yomar);
    }

    public function test_a_user_gets_the_permissions_of_their_roles(): void
    {
        $catalog = $this->catalogOf('demo@example.com');

        $this->assertSame(['coder'], $catalog->agentSlugs());
        $this->assertSame(['api'], $catalog->repositorySlugs());
    }

    public function test_direct_permissions_add_to_those_of_the_roles(): void
    {
        $catalog = $this->catalogOf('luis@example.com');

        $this->assertSame(['coder'], $catalog->agentSlugs());
        $this->assertSame(['api', 'web'], $catalog->repositorySlugs());
        $this->assertFalse($catalog->hasAgent('revisor'));
    }

    public function test_a_user_without_roles_gets_only_their_direct_permissions(): void
    {
        $user = User::factory()->for($this->yomar)->create();
        UserPermission::create(['user_id' => $user->id, 'agente_id' => Agent::query()->where('slug', 'revisor')->value('id')]);

        $catalog = app(PlanCatalog::class)->for($this->yomar->id, $user->id);

        $this->assertSame(['revisor'], $catalog->agentSlugs());
        $this->assertSame([], $catalog->repositorySlugs());
    }

    public function test_a_revoked_permission_no_longer_counts_on_the_next_call(): void
    {
        $this->assertTrue($this->catalogOf('luis@example.com')->hasRepository('web'));

        UserPermission::query()->where('repositorio_id', Repository::query()->where('slug', 'web')->value('id'))->delete();

        $this->assertFalse($this->catalogOf('luis@example.com')->hasRepository('web'));
    }

    public function test_the_permissions_of_another_tenant_do_not_count(): void
    {
        $other = Tenant::query()->where('slug', 'otro-tenant')->firstOrFail();
        $outsider = User::query()->where('email', 'otro@example.com')->firstOrFail();

        // Aunque se le pida con su id de usuario, en yomar no tiene nada.
        $catalog = app(PlanCatalog::class)->for($this->yomar->id, $outsider->id);
        $this->assertSame([], $catalog->agentSlugs());

        app(TenantContext::class)->set($other);
        $this->assertSame([], app(PlanCatalog::class)->for($other->id, User::query()->where('email', 'luis@example.com')->value('id'))->agentSlugs());
    }

    public function test_the_number_of_queries_does_not_grow_with_the_roles(): void
    {
        $luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        foreach (Role::factory()->count(5)->create() as $role) {
            $luis->roles()->attach($role);
            RolePermission::create(['rol_id' => $role->id, 'agente_id' => Agent::factory()->create()->id]);
        }

        DB::enableQueryLog();
        $catalog = app(PlanCatalog::class)->for($this->yomar->id, $luis->id);

        $this->assertCount(6, $catalog->agentSlugs());
        $this->assertCount(2, DB::getQueryLog());
    }

    public function test_the_api_shows_the_catalog_without_private_data(): void
    {
        Passport::actingAs(User::query()->where('email', 'luis@example.com')->firstOrFail());

        $response = $this->getJson('/api/v1/tenants/yomar/catalogo')
            ->assertOk()
            ->assertJsonPath('data.agentes.0.id', 'coder')
            ->assertJsonPath('data.repositorios', [['id' => 'api'], ['id' => 'web']]);

        $this->assertStringNotContainsString('/repos/', $response->getContent());
        $this->assertStringNotContainsString('yomar/api', $response->getContent());
    }

    public function test_the_catalog_of_another_tenant_is_not_reachable(): void
    {
        Passport::actingAs(User::query()->where('email', 'luis@example.com')->firstOrFail());

        $this->getJson('/api/v1/tenants/otro-tenant/catalogo')->assertNotFound();
    }

    private function catalogOf(string $email): Catalog
    {
        return app(PlanCatalog::class)->for($this->yomar->id, User::query()->where('email', $email)->value('id'));
    }
}
