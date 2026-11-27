<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * T03: la API acepta tokens de Passport, que se obtienen con email y contraseña
 * (POST /api/v1/auth/login), igual para la web (BFF), una CLI u otro cliente.
 */
class AuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Los tokens del login por contraseña son tokens personales: Passport necesita su cliente.
        app(ClientRepository::class)->createPersonalAccessGrantClient('api');
    }

    public function test_me_returns_the_user_of_the_token_and_their_tenant(): void
    {
        $user = User::factory()->create();
        Passport::actingAs($user);

        $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertExactJson([
                'usuario' => ['id' => $user->id, 'nombre' => $user->name, 'email' => $user->email],
                'tenant' => ['id' => $user->tenant->id, 'slug' => $user->tenant->slug, 'nombre' => $user->tenant->nombre, 'estado' => 'activo'],
            ]);
    }

    public function test_a_laravel_web_session_does_not_authenticate_the_api(): void
    {
        $this->actingAs(User::factory()->create(), 'web');

        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_logging_in_with_a_password_returns_a_token_named_after_the_client(): void
    {
        $user = User::factory()->create();

        $response = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password', 'cliente' => 'cli'])
            ->assertCreated()
            ->assertJsonPath('usuario.id', $user->id);

        $this->assertSame('cli', $user->tokens()->sole()->name);
        $this->withToken($response->json('token'))->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('usuario.email', $user->email);
    }

    public function test_a_password_token_lasts_eight_hours(): void
    {
        $user = User::factory()->create();

        $response = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password', 'cliente' => 'cli'])->assertCreated();

        $claims = json_decode(base64_decode(strtr(explode('.', $response->json('token'))[1], '-_', '+/')), true);
        $this->assertEqualsWithDelta(8 * 60 * 60, $claims['exp'] - $claims['iat'], 1);
        $this->assertEqualsWithDelta(now()->addHours(8)->timestamp, Carbon::parse($response->json('expiraEn'))->timestamp, 2);
    }

    public function test_the_client_name_is_required(): void
    {
        $user = User::factory()->create();

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cliente');
    }

    public function test_wrong_credentials_are_rejected_without_saying_which_part_failed(): void
    {
        $user = User::factory()->create();

        $wrongPassword = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'otra', 'cliente' => 'cli'])
            ->assertUnprocessable()
            ->json('errors');
        $unknownUser = $this->postJson('/api/v1/auth/login', ['email' => 'nadie@example.com', 'password' => 'password', 'cliente' => 'cli'])
            ->assertUnprocessable()
            ->json('errors');

        $this->assertSame($wrongPassword, $unknownUser);
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_repeated_login_attempts_are_throttled(): void
    {
        $user = User::factory()->create();

        foreach (range(1, 5) as $attempt) {
            $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'otra', 'cliente' => 'cli'])->assertUnprocessable();
        }

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password', 'cliente' => 'cli'])->assertTooManyRequests();
    }

    public function test_logging_out_revokes_a_password_token(): void
    {
        $user = User::factory()->create();
        $token = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password', 'cliente' => 'cli'])->json('token');
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_laravel_serves_no_login_page_nor_oauth_flow(): void
    {
        // Por ahora no hay OAuth: Laravel no muestra páginas y los tokens solo salen de /api/v1/auth/login.
        $this->get('/login')->assertNotFound();
        $this->get('/oauth/authorize')->assertNotFound();
        $this->postJson('/oauth/token', ['grant_type' => 'password'])->assertNotFound();
    }

    public function test_logging_out_leaves_the_other_clients_signed_in(): void
    {
        $user = User::factory()->create();
        $web = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password', 'cliente' => 'web'])->json('token');
        $cli = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password', 'cliente' => 'cli'])->json('token');

        $this->withToken($web)->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->app['auth']->forgetGuards();

        $this->withToken($web)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($cli)->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_the_api_requires_a_token(): void
    {
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->postJson('/api/v1/auth/logout')->assertUnauthorized();
        $this->getJson('/api/v1/tenants/yomar/conversaciones')->assertUnauthorized();
        $this->postJson('/api/v1/tenants/yomar/conversaciones')->assertUnauthorized();
    }
}
