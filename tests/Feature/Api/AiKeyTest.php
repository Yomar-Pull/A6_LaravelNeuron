<?php

namespace Tests\Feature\Api;

use App\Models\AiKey;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Cada usuario configura su propia clave de IA. Se guarda cifrada, la API nunca la devuelve y nadie
 * más (ni otro usuario de su tenant) la ve ni la cambia.
 */
class AiKeyTest extends TestCase
{
    use RefreshDatabase;
    private const KEY = 'sk-ant-clave-de-prueba-de-luis';
    private Tenant $tenant;
    private User $user;
    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::factory()->create(['slug' => 'yomar']);
        $this->user = User::factory()->for($this->tenant)->create();
        Passport::actingAs($this->user);
    }
    public function test_the_user_configures_the_key_and_the_api_never_returns_it(): void
    {
        $this->getJson('/api/v1/tenants/yomar/clave-ia')->assertOk()->assertJsonPath('configurada', false);

        $response = $this->putJson('/api/v1/tenants/yomar/clave-ia', ['clave' => self::KEY])
            ->assertOk()
            ->assertJsonPath('configurada', true)
            ->assertJsonPath('proveedor', 'anthropic');
        $this->assertStringNotContainsString(self::KEY, $response->getContent());
        $this->assertStringNotContainsString(self::KEY, $this->getJson('/api/v1/tenants/yomar/clave-ia')->assertJsonPath('configurada', true)->getContent());
    }
    public function test_the_key_is_stored_encrypted_in_the_tenant_of_the_user(): void
    {
        $this->putJson('/api/v1/tenants/yomar/clave-ia', ['clave' => self::KEY])->assertOk();

        $row = DB::table('claves_ia')->sole();
        $this->assertNotSame(self::KEY, $row->clave);
        $this->assertSame(self::KEY, Crypt::decryptString($row->clave));
        $this->assertSame([$this->tenant->id, $this->user->id], [$row->tenant_id, $row->user_id]);
    }
    public function test_configuring_it_again_replaces_the_previous_one(): void
    {
        $this->putJson('/api/v1/tenants/yomar/clave-ia', ['clave' => self::KEY])->assertOk();
        $this->putJson('/api/v1/tenants/yomar/clave-ia', ['clave' => 'sk-ant-otra-clave-de-prueba'])->assertOk();

        $this->assertSame('sk-ant-otra-clave-de-prueba', AiKey::withoutTenantScope()->sole()->clave);
    }
    public function test_the_user_can_remove_the_key(): void
    {
        $this->putJson('/api/v1/tenants/yomar/clave-ia', ['clave' => self::KEY])->assertOk();

        $this->deleteJson('/api/v1/tenants/yomar/clave-ia')->assertNoContent();

        $this->getJson('/api/v1/tenants/yomar/clave-ia')->assertJsonPath('configurada', false);
        $this->assertSame(0, AiKey::withoutTenantScope()->count());
    }
    public function test_another_user_of_the_tenant_neither_sees_nor_removes_it(): void
    {
        $this->putJson('/api/v1/tenants/yomar/clave-ia', ['clave' => self::KEY])->assertOk();

        Passport::actingAs(User::factory()->for($this->tenant)->create());
        $this->getJson('/api/v1/tenants/yomar/clave-ia')->assertJsonPath('configurada', false);
        $this->deleteJson('/api/v1/tenants/yomar/clave-ia')->assertNoContent();

        $this->assertSame($this->user->id, AiKey::withoutTenantScope()->sole()->user_id);
    }
    public function test_the_key_is_required_and_must_look_like_one(): void
    {
        $this->putJson('/api/v1/tenants/yomar/clave-ia', [])->assertUnprocessable()->assertJsonValidationErrors('clave');
        $this->putJson('/api/v1/tenants/yomar/clave-ia', ['clave' => 'corta'])->assertUnprocessable()->assertJsonValidationErrors('clave');
        $this->assertSame(0, AiKey::withoutTenantScope()->count());
    }
}
