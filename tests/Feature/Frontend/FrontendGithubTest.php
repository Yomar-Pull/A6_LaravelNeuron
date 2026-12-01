<?php

namespace Tests\Feature\Frontend;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * La cuenta de GitHub del frontend (contrato de A5). A6 no vincula cuentas de GitHub: no hay ninguna
 * vinculada, vincular una responde 501 con el motivo y desvincular no tiene nada que hacer.
 */
class FrontendGithubTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void
    {
        parent::setUp();
        Passport::actingAs(User::factory()->for(Tenant::factory()->create(['slug' => 'yomar']))->create());
    }
    public function test_no_account_is_linked(): void
    {
        $this->getJson('/api/me/github', ['X-Tenant' => 'yomar'])
            ->assertOk()
            ->assertExactJson(['data' => null]);
    }
    public function test_connecting_is_not_implemented_in_a6_with_the_reason_501(): void
    {
        $this->postJson('/api/me/github/connect', [], ['X-Tenant' => 'yomar'])
            ->assertStatus(501)
            ->assertExactJson(['error' => [
                'code' => 'NOT_IMPLEMENTED',
                'message' => 'Vincular GitHub no está disponible en A6: los repositorios son carpetas locales del servidor.',
            ]]);
    }
    public function test_unlinking_without_an_account_has_nothing_to_do(): void
    {
        $this->deleteJson('/api/me/github', [], ['X-Tenant' => 'yomar'])->assertNoContent();
    }
}
