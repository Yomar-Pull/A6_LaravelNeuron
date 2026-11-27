<?php

namespace Tests\Feature\Tenancy;

use App\Enums\TenantStatus;
use App\Enums\UserStatus;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Cada usuario pertenece a un solo tenant (su cuenta es la de su empresa). El tenant va en la ruta
 * (/api/v1/tenants/{slug}/…) y tiene que ser el suyo: otro tenant no existe para él (404); si su
 * cuenta o su tenant están suspendidos, se le dice (403).
 */
class TenantAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_user_enters_their_tenant(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'yomar']);
        Passport::actingAs(User::factory()->for($tenant)->create());

        $this->getJson('/api/v1/tenants/yomar/conversaciones')->assertOk();
    }

    public function test_another_tenant_does_not_exist_for_the_user(): void
    {
        Tenant::factory()->create(['slug' => 'otro']);
        Passport::actingAs(User::factory()->create());

        $this->getJson('/api/v1/tenants/otro/conversaciones')->assertNotFound();
        $this->postJson('/api/v1/tenants/otro/conversaciones')->assertNotFound();
    }

    public function test_an_unknown_tenant_looks_the_same_as_another_one(): void
    {
        Passport::actingAs(User::factory()->create());

        $this->getJson('/api/v1/tenants/no-existe/conversaciones')->assertNotFound();
    }

    public function test_a_suspended_user_is_told_access_is_forbidden(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'yomar']);
        Passport::actingAs(User::factory()->for($tenant)->suspended()->create());

        $this->getJson('/api/v1/tenants/yomar/conversaciones')
            ->assertForbidden()
            ->assertJsonPath('message', 'Tu cuenta está suspendida.');
    }

    public function test_the_users_of_a_suspended_tenant_are_told_access_is_forbidden(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'yomar', 'estado' => TenantStatus::Suspended]);
        Passport::actingAs(User::factory()->for($tenant)->create());

        $this->getJson('/api/v1/tenants/yomar/conversaciones')
            ->assertForbidden()
            ->assertJsonPath('message', 'Este tenant está suspendido.');
    }

    public function test_me_returns_the_tenant_of_the_user(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'yomar', 'nombre' => 'Yomar']);
        $user = User::factory()->for($tenant)->create();
        Passport::actingAs($user);

        $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('usuario.email', $user->email)
            ->assertJsonPath('tenant', ['id' => $tenant->id, 'slug' => 'yomar', 'nombre' => 'Yomar', 'estado' => 'activo']);
    }

    public function test_user_status_is_stored_in_spanish(): void
    {
        $user = User::factory()->suspended()->create();

        $this->assertSame(UserStatus::Suspended, $user->fresh()->estado);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'estado' => 'suspendido']);
    }
}
