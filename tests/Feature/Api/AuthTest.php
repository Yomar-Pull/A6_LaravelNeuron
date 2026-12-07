<?php

namespace Tests\Feature\Api;

use App\Enums\TenantStatus;
use App\Enums\UserStatus;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * La sesión: un token de Passport que se obtiene con email y contraseña (POST /api/auth/login) en la
 * empresa de `X-Tenant`, y que solo sirve en ella. Los errores llegan como `{"error": {"code", "message"}}`.
 */
class AuthTest extends TestCase
{
    use InteractsWithTenants;

    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->enterTenant($this->createTenant('yomar'));
        $this->user = User::factory()->create(['email' => 'ana@example.com']);
    }

    public function test_a_missing_or_unknown_tenant_is_tenant_not_found(): void
    {
        $this->postJson('/api/auth/login', ['email' => 'ana@example.com', 'password' => 'password'], ['X-Tenant' => 'nadie'])
            ->assertNotFound()
            ->assertExactJson(['error' => ['code' => 'TENANT_NOT_FOUND', 'message' => 'Esa empresa no existe.']]);

        $this->withoutHeader('X-Tenant')->postJson('/api/auth/login', ['email' => 'ana@example.com', 'password' => 'password'])->assertNotFound()->assertJsonPath('error.code', 'TENANT_NOT_FOUND');
        // Ni en la dirección: solo cuenta el header.
        $this->postJson('/api/auth/login?tenant=yomar', ['email' => 'ana@example.com', 'password' => 'password'])->assertNotFound();
    }

    public function test_logging_in_returns_a_bearer_token_that_opens_the_session(): void
    {
        $response = $this->login(['deviceName' => 'Web'])
            ->assertOk()
            ->assertJsonPath('tokenType', 'Bearer')
            ->assertJsonPath('user', ['id' => $this->user->id, 'name' => $this->user->name, 'email' => 'ana@example.com', 'createdAt' => $this->user->created_at->toIso8601String()]);

        $this->assertSame('Web', $this->user->tokens()->sole()->name);
        $this->withToken($response->json('token'))->getJson('/api/conversations')->assertOk();
    }

    public function test_a_password_token_lasts_eight_hours(): void
    {
        $response = $this->login()->assertOk();

        $claims = json_decode(base64_decode(strtr(explode('.', $response->json('token'))[1], '-_', '+/')), true);
        $this->assertEqualsWithDelta(8 * 60 * 60, $claims['exp'] - $claims['iat'], 1);
        $this->assertEqualsWithDelta(now()->addHours(8)->timestamp, Carbon::parse($response->json('expiresAt'))->timestamp, 2);
    }

    public function test_a_wrong_password_an_unknown_user_and_a_user_of_another_tenant_get_the_same_error(): void
    {
        $this->createTenant('otro')->run(fn () => User::factory()->create(['email' => 'otro@example.com']));

        $wrongPassword = $this->login(['password' => 'incorrecta'])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonPath('error.details.email.0', __('auth.failed'));
        $unknown = $this->login(['email' => 'nadie@example.com'])->assertUnprocessable();
        $otherTenant = $this->login(['email' => 'otro@example.com'])->assertUnprocessable();

        $this->assertSame($wrongPassword->json(), $unknown->json());
        $this->assertSame($wrongPassword->json(), $otherTenant->json());
        $this->assertSame(0, $this->user->tokens()->count());
    }

    public function test_a_suspended_account_does_not_get_a_token(): void
    {
        $this->user->forceFill(['estado' => UserStatus::Suspended])->save();

        $this->login()->assertForbidden()
            ->assertExactJson(['error' => ['code' => 'ACCOUNT_SUSPENDED', 'message' => 'Tu cuenta está suspendida.']]);
        $this->assertSame(0, $this->user->tokens()->count());
    }

    public function test_the_users_of_a_suspended_tenant_do_not_get_a_token(): void
    {
        $this->tenant->update(['estado' => TenantStatus::Suspended]);

        $this->login()->assertForbidden()
            ->assertExactJson(['error' => ['code' => 'ACCOUNT_SUSPENDED', 'message' => 'Esta empresa está suspendida.']]);
        $this->assertSame(0, $this->user->tokens()->count());
    }

    public function test_an_email_sent_as_a_list_is_a_validation_error(): void
    {
        $this->postJson('/api/auth/login', ['email' => ['ana@example.com'], 'password' => 'password'])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => ['email']]]);
    }

    public function test_repeated_login_attempts_are_throttled(): void
    {
        foreach (range(1, 5) as $attempt) {
            $this->login(['password' => 'otra'])->assertUnprocessable();
        }

        // Retry-After: cuántos segundos esperar antes de volver a intentarlo.
        $this->login()->assertTooManyRequests()->assertJsonPath('error.code', 'TOO_MANY_REQUESTS')
            ->assertHeader('Retry-After');
    }

    public function test_a_real_token_only_works_with_the_tenant_that_issued_it(): void
    {
        $token = $this->login()->json('token');
        // En la otra empresa hay un usuario con el mismo id y el mismo email.
        $this->createTenant('otro')->run(fn () => User::factory()->create(['id' => $this->user->id, 'email' => 'ana@example.com']));
        $this->forgetSession();

        $this->withToken($token)->getJson('/api/conversations', ['X-Tenant' => 'otro'])->assertUnauthorized()->assertJsonPath('error.code', 'UNAUTHENTICATED');
        $this->forgetSession();
        $this->withToken($token)->getJson('/api/conversations')->assertOk();
    }

    public function test_logging_out_revokes_that_token_and_leaves_the_other_sessions(): void
    {
        $web = $this->login(['deviceName' => 'Web'])->json('token');
        $cli = $this->login(['deviceName' => 'CLI'])->json('token');

        $this->withToken($web)->postJson('/api/auth/logout')->assertNoContent();
        $this->forgetSession();

        $this->withToken($web)->getJson('/api/conversations')->assertUnauthorized();
        $this->forgetSession();
        $this->withToken($cli)->getJson('/api/conversations')->assertOk();
    }

    public function test_logging_out_of_one_tenant_does_not_touch_the_other(): void
    {
        $this->createTenant('otro')->run(fn () => User::factory()->create(['email' => 'ana@example.com']));
        $here = $this->login()->json('token');
        $there = $this->postJson('/api/auth/login', ['email' => 'ana@example.com', 'password' => 'password'], ['X-Tenant' => 'otro'])->json('token');

        $this->withToken($here)->postJson('/api/auth/logout')->assertNoContent();
        $this->forgetSession();

        $this->withToken($there)->getJson('/api/conversations', ['X-Tenant' => 'otro'])->assertOk();
    }

    #[TestWith(['usuario'])]
    #[TestWith(['empresa'])]
    public function test_a_suspended_user_or_company_cannot_log_in_and_gets_no_session(string $suspended): void
    {
        $this->suspend($suspended);

        $this->login()
            ->assertForbidden()
            ->assertExactJson(['error' => ['code' => 'ACCOUNT_SUSPENDED', 'message' => $suspended === 'usuario' ? 'Tu cuenta está suspendida.' : 'Esta empresa está suspendida.']]);
        $this->assertSame(0, $this->user->tokens()->count());
        // Sin la contraseña correcta, el mismo error de siempre: no revela que la cuenta existe.
        $this->login(['password' => 'otra'])->assertUnprocessable()->assertJsonPath('error.code', 'VALIDATION_ERROR');
    }

    #[TestWith(['usuario'])]
    #[TestWith(['empresa'])]
    public function test_suspending_closes_every_session_and_reactivating_does_not_reopen_them(string $suspended): void
    {
        $web = $this->login(['deviceName' => 'Web'])->json('token');
        $cli = $this->login(['deviceName' => 'CLI'])->json('token');

        $this->suspend($suspended);
        $this->assertSame([true], $this->user->tokens()->pluck('revoked')->unique()->all());
        // La sesión ya está cerrada, pero el frontend dice "suspendida" y no "tu sesión venció".
        foreach ([$web, $cli] as $token) {
            $this->forgetSession();
            $this->withToken($token)->getJson('/api/conversations')->assertForbidden()->assertJsonPath('error.code', 'ACCOUNT_SUSPENDED');
        }
        $this->reactivate($suspended);

        foreach ([$web, $cli] as $token) {
            $this->forgetSession();
            $this->withToken($token)->getJson('/api/conversations')->assertUnauthorized();
        }
        // Una sesión del mismo segundo que la suspensión cuenta como de antes (los tokens se guardan sin fracciones).
        $this->travel(1)->seconds();
        $this->forgetSession();
        $this->withToken($this->login()->json('token'))->getJson('/api/conversations')->assertOk();
    }

    /** Una suspensión hecha directo en la base no pasa por AccountSuspension: el token cae al usarlo. */
    public function test_a_session_used_after_a_suspension_made_in_the_database_stops_working(): void
    {
        $token = $this->login()->json('token');
        User::query()->whereKey($this->user->id)->update(['estado' => 'suspendido']);

        $this->withToken($token)->getJson('/api/conversations')->assertForbidden()->assertJsonPath('error.code', 'ACCOUNT_SUSPENDED');
        User::query()->whereKey($this->user->id)->update(['estado' => 'activo']);
        $this->forgetSession();

        $this->withToken($token)->getJson('/api/conversations')->assertUnauthorized();
    }

    /**
     * Suspendido y reactivado directo en la base, sin usar la sesión entretanto: la base guardó cuándo lo
     * suspendieron y los tokens de antes ya no sirven. Iniciar sesión otra vez sí.
     */
    #[TestWith(['usuario'])]
    #[TestWith(['empresa'])]
    public function test_a_session_not_used_during_a_suspension_made_in_the_database_does_not_come_back(string $suspended): void
    {
        $token = $this->login()->json('token');
        $owner = $suspended === 'usuario' ? User::query()->whereKey($this->user->id) : Tenant::query()->whereKey($this->tenant->id);

        $owner->update(['estado' => 'suspendido']);
        $owner->update(['estado' => 'activo']);
        // En producción cada petición lee la empresa de la base.
        $this->tenant->refresh();
        $this->forgetSession();

        $this->withToken($token)->getJson('/api/conversations')->assertUnauthorized();
        $this->assertTrue($this->user->tokens()->sole()->revoked);
        $this->travel(1)->seconds();
        $this->forgetSession();
        $this->withToken($this->login()->json('token'))->getJson('/api/conversations')->assertOk();
    }

    /** Solo se cree a un token con la firma de Passport: otra firma con el mismo id es un 401 común. */
    public function test_a_closed_session_only_says_suspended_with_the_real_token(): void
    {
        $token = $this->login()->json('token');
        $this->suspend('usuario');
        [$header, $claims] = explode('.', $token);

        $this->withToken("{$header}.{$claims}.".rtrim(strtr(base64_encode(random_bytes(256)), '+/', '-_'), '='))
            ->getJson('/api/conversations')->assertUnauthorized()->assertJsonPath('error.code', 'UNAUTHENTICATED');
        $this->forgetSession();
        $this->withToken($token)->getJson('/api/conversations')->assertForbidden()->assertJsonPath('error.code', 'ACCOUNT_SUSPENDED');
    }

    public function test_the_api_requires_a_token(): void
    {
        $this->getJson('/api/conversations')->assertUnauthorized()->assertJsonPath('error.code', 'UNAUTHENTICATED');
        $this->postJson('/api/auth/logout')->assertUnauthorized();
        $this->postJson('/api/chat', ['message' => 'Hola'])->assertUnauthorized();
    }

    public function test_a_laravel_web_session_does_not_authenticate_the_api(): void
    {
        $this->actingAs($this->user, 'web');

        $this->getJson('/api/conversations')->assertUnauthorized();
    }

    public function test_laravel_serves_no_login_page_nor_oauth_flow(): void
    {
        // Por ahora no hay OAuth: los tokens solo salen de /api/auth/login.
        $this->get('/login')->assertNotFound();
        $this->get('/oauth/authorize')->assertNotFound();
        $this->postJson('/oauth/token', ['grant_type' => 'password'])->assertNotFound();
    }

    /** @param  array<string, string>  $data */
    private function login(array $data = []): TestResponse
    {
        return $this->postJson('/api/auth/login', ['email' => 'ana@example.com', 'password' => 'password', ...$data]);
    }

    private function suspend(string $who): void
    {
        ($who === 'usuario' ? $this->user->refresh() : $this->tenant)->forceFill(['estado' => 'suspendido'])->save();
    }

    private function reactivate(string $who): void
    {
        ($who === 'usuario' ? $this->user->refresh() : $this->tenant)->forceFill(['estado' => 'activo'])->save();
    }

    /** Entre peticiones del mismo test Laravel recuerda al usuario: en producción cada petición empieza de cero. */
    private function forgetSession(): void
    {
        $this->app['auth']->forgetGuards();
    }
}
