<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Laravel\Passport\Passport;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * La cuenta de GitHub del frontend (contrato de A5). A6 no vincula cuentas de GitHub: no hay ninguna
 * vinculada, vincular una responde 501 con el motivo y desvincular no tiene nada que hacer.
 */
class FrontendGithubTest extends TestCase
{
    use InteractsWithTenants;
    protected function setUp(): void
    {
        parent::setUp();
        $this->enterTenant($this->createTenant('yomar'));
        Passport::actingAs(User::factory()->create());
    }
    public function test_no_account_is_linked(): void
    {
        $this->getJson('/api/me/github')
            ->assertOk()
            ->assertExactJson(['data' => null]);
    }
    public function test_connecting_is_not_implemented_in_a6_with_the_reason_501(): void
    {
        $this->postJson('/api/me/github/connect')
            ->assertStatus(501)
            ->assertExactJson(['error' => [
                'code' => 'NOT_IMPLEMENTED',
                'message' => 'Vincular GitHub no está disponible en A6: los repositorios son carpetas locales del servidor.',
            ]]);
    }
    public function test_unlinking_without_an_account_has_nothing_to_do(): void
    {
        $this->deleteJson('/api/me/github')->assertNoContent();
    }
}
