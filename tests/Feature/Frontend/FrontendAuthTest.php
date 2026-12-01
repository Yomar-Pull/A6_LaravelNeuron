<?php

namespace Tests\Feature\Frontend;

use App\Enums\UserStatus;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * El frontend compartido con A5 entra con su contrato: el tenant viaja en `X-Tenant` y los errores
 * llegan como `{"error": {"code", "message"}}`, que el frontend traduce por su `code`.
 */
class FrontendAuthTest extends TestCase
{
    use RefreshDatabase;
    private Tenant $tenant;
    private User $user;
    protected function setUp(): void
    {
        parent::setUp();
        app(ClientRepository::class)->createPersonalAccessGrantClient('api');
        $this->tenant = Tenant::factory()->create(['slug' => 'yomar']);
        $this->user = User::factory()->for($this->tenant)->create(['email' => 'ana@example.com']);
    }
    public function test_status_confirms_the_tenant_of_the_header(): void
    {
        $this->getJson('/api/status', ['X-Tenant' => 'yomar'])
            ->assertOk()
            ->assertExactJson(['status' => 'ok', 'tenant' => ['id' => 'yomar']]);
    }
    public function test_a_missing_or_unknown_tenant_is_tenant_not_found(): void
    {
        $this->getJson('/api/status')->assertNotFound()->assertJsonPath('error.code', 'TENANT_NOT_FOUND');
        $this->postJson('/api/auth/login', ['email' => 'ana@example.com', 'password' => 'password'], ['X-Tenant' => 'nadie'])
            ->assertNotFound()
            ->assertExactJson(['error' => ['code' => 'TENANT_NOT_FOUND', 'message' => 'Esa empresa no existe.']]);
    }
    public function test_logging_in_returns_a_bearer_token_that_opens_the_session(): void
    {
        $response = $this->postJson('/api/auth/login', ['email' => 'ana@example.com', 'password' => 'password', 'deviceName' => 'Web'], ['X-Tenant' => 'yomar'])
            ->assertOk()
            ->assertJsonPath('tokenType', 'Bearer')
            ->assertJsonPath('user', ['id' => $this->user->id, 'name' => $this->user->name, 'email' => 'ana@example.com', 'createdAt' => $this->user->created_at->toIso8601String()]);

        $this->assertNotNull($response->json('expiresAt'));
        $this->assertSame('Web', $this->user->tokens()->sole()->name);
        $this->withToken($response->json('token'))->getJson('/api/me', ['X-Tenant' => 'yomar'])
            ->assertOk()
            ->assertJsonPath('data.email', 'ana@example.com');
    }
    public function test_a_wrong_password_and_a_user_of_another_tenant_get_the_same_validation_error(): void
    {
        $other = User::factory()->for(Tenant::factory()->create(['slug' => 'otro']))->create(['email' => 'otro@example.com']);

        $wrongPassword = $this->postJson('/api/auth/login', ['email' => 'ana@example.com', 'password' => 'incorrecta'], ['X-Tenant' => 'yomar'])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonPath('error.details.email.0', __('auth.failed'));
        $otherTenant = $this->postJson('/api/auth/login', ['email' => $other->email, 'password' => 'password'], ['X-Tenant' => 'yomar'])
            ->assertUnprocessable();

        $this->assertSame($wrongPassword->json(), $otherTenant->json());
        $this->assertSame(0, $other->tokens()->count());
    }
    public function test_a_token_only_works_with_the_tenant_that_issued_it(): void
    {
        Tenant::factory()->create(['slug' => 'otro']);
        Passport::actingAs($this->user);

        $this->getJson('/api/me', ['X-Tenant' => 'otro'])->assertUnauthorized()->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }
    public function test_without_a_token_the_session_is_unauthenticated(): void
    {
        $this->getJson('/api/me', ['X-Tenant' => 'yomar'])->assertUnauthorized()->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }
    public function test_a_suspended_user_is_forbidden_with_the_reason(): void
    {
        $this->user->forceFill(['estado' => UserStatus::Suspended])->save();
        Passport::actingAs($this->user);

        $this->getJson('/api/me', ['X-Tenant' => 'yomar'])
            ->assertForbidden()
            ->assertExactJson(['error' => ['code' => 'FORBIDDEN', 'message' => 'Tu cuenta está suspendida.']]);
    }
    public function test_logging_out_revokes_the_token(): void
    {
        $token = $this->postJson('/api/auth/login', ['email' => 'ana@example.com', 'password' => 'password'], ['X-Tenant' => 'yomar'])->json('token');

        $this->withToken($token)->postJson('/api/auth/logout', [], ['X-Tenant' => 'yomar'])->assertNoContent();

        $this->assertTrue($this->user->tokens()->sole()->revoked);
    }
}
