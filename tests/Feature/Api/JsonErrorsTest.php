<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * La API responde siempre JSON, aunque el cliente no envíe `Accept: application/json`
 * (p. ej. Postman o curl sin cabeceras): nunca páginas HTML ni redirecciones.
 */
class JsonErrorsTest extends TestCase
{
    use InteractsWithTenants;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enterTenant($this->createTenant('yomar'));
    }

    public function test_a_validation_error_is_json(): void
    {
        $this->post('/api/auth/login', ['email' => 'no-es-email'])
            ->assertUnprocessable()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => ['email', 'password']]]);
    }

    public function test_wrong_credentials_are_json(): void
    {
        $user = User::factory()->create();

        $this->post('/api/auth/login', ['email' => $user->email, 'password' => 'otra'])
            ->assertUnprocessable()
            ->assertJsonPath('error.message', __('auth.failed'));
    }

    public function test_a_missing_token_is_json(): void
    {
        $this->get('/api/me')
            ->assertUnauthorized()
            ->assertExactJson(['error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Tu sesión no es válida o venció.']]);
    }

    public function test_an_unknown_route_is_json(): void
    {
        $this->get('/api/no-existe')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/json');
    }

    public function test_a_successful_login_works_without_json_headers(): void
    {
        $user = User::factory()->create();

        $this->post('/api/auth/login', ['email' => $user->email, 'password' => 'password'])
            ->assertOk()
            ->assertJsonStructure(['token', 'expiresAt', 'user']);
    }
}
