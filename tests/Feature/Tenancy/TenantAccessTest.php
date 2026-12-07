<?php

namespace Tests\Feature\Tenancy;

use App\Enums\TenantStatus;
use App\Enums\UserStatus;
use App\Models\Tenant;
use App\Models\User;
use Laravel\Passport\Passport;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Una cuenta o una empresa suspendida no entra: 403 con el motivo (EnsureActiveAccount). Que el token de
 * una empresa no sirva en otra lo prueba AuthTest.
 */
class TenantAccessTest extends TestCase
{
    use InteractsWithTenants;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->enterTenant($this->createTenant('yomar'));
    }

    public function test_an_active_user_enters_their_tenant(): void
    {
        Passport::actingAs(User::factory()->create());

        $this->getJson('/api/conversations')->assertOk();
    }

    public function test_a_suspended_user_is_told_access_is_forbidden(): void
    {
        Passport::actingAs(User::factory()->suspended()->create());

        $this->getJson('/api/conversations')
            ->assertForbidden()
            ->assertExactJson(['error' => ['code' => 'ACCOUNT_SUSPENDED', 'message' => 'Tu cuenta está suspendida.']]);
    }

    public function test_the_users_of_a_suspended_tenant_are_told_access_is_forbidden(): void
    {
        Passport::actingAs(User::factory()->create());
        $this->tenant->update(['estado' => TenantStatus::Suspended]);

        $this->getJson('/api/conversations')
            ->assertForbidden()
            ->assertExactJson(['error' => ['code' => 'ACCOUNT_SUSPENDED', 'message' => 'Esta empresa está suspendida.']]);
    }

    public function test_a_suspended_account_is_forbidden_before_looking_for_the_conversation(): void
    {
        Passport::actingAs(User::factory()->suspended()->create());

        $this->getJson('/api/conversations/01JNOEXISTE0000000000000000/messages')->assertForbidden();
    }

    public function test_user_status_is_stored_in_spanish(): void
    {
        $user = User::factory()->suspended()->create();

        $this->assertSame(UserStatus::Suspended, $user->fresh()->estado);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'estado' => 'suspendido']);
    }
}
