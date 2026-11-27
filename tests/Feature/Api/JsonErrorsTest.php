<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\ClientRepository;
use Tests\TestCase;

/**
 * La API responde siempre JSON, aunque el cliente no envíe `Accept: application/json`
 * (p. ej. Postman o curl sin cabeceras): nunca páginas HTML ni redirecciones.
 */
class JsonErrorsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_validation_error_is_json(): void
    {
        $this->post('/api/v1/auth/login', ['email' => 'no-es-email'])
            ->assertUnprocessable()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonValidationErrors(['email', 'password', 'cliente']);
    }

    public function test_wrong_credentials_are_json(): void
    {
        $user = User::factory()->create();

        $this->post('/api/v1/auth/login', ['email' => $user->email, 'password' => 'otra', 'cliente' => 'postman'])
            ->assertUnprocessable()
            ->assertJsonPath('message', __('auth.failed'));
    }

    public function test_a_missing_token_is_json(): void
    {
        $this->get('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_an_unknown_route_is_json(): void
    {
        $this->get('/api/v1/no-existe')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/json');
    }

    public function test_a_successful_login_works_without_json_headers(): void
    {
        app(ClientRepository::class)->createPersonalAccessGrantClient('api');
        $user = User::factory()->create();

        $this->post('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password', 'cliente' => 'postman'])
            ->assertCreated()
            ->assertJsonStructure(['token', 'expiraEn', 'usuario']);
    }
}
