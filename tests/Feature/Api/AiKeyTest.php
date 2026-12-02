<?php

namespace Tests\Feature\Api;

use App\Models\AiKey;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Cada usuario configura su propia clave de IA. Se guarda cifrada, la API nunca la devuelve y nadie
 * más (ni otro usuario de su tenant) la ve ni la cambia.
 */
class AiKeyTest extends TestCase
{
    use InteractsWithTenants;
    private const KEY = 'sk-ant-clave-de-prueba-de-luis';
    private User $user;
    protected function setUp(): void
    {
        parent::setUp();
        $this->enterTenant($this->createTenant('yomar'));
        $this->user = User::factory()->create();
        Passport::actingAs($this->user);
    }
    public function test_the_user_configures_the_key_and_the_api_never_returns_it(): void
    {
        $this->getJson('/api/me/ai-key')->assertOk()->assertJsonPath('configured', false);

        $response = $this->putJson('/api/me/ai-key', ['key' => self::KEY])
            ->assertOk()
            ->assertJsonPath('configured', true)
            ->assertJsonPath('provider', 'anthropic');
        $this->assertStringNotContainsString(self::KEY, $response->getContent());
        $this->assertStringNotContainsString(self::KEY, $this->getJson('/api/me/ai-key')->assertJsonPath('configured', true)->getContent());
    }
    public function test_the_key_is_stored_encrypted_only_in_the_tenant_of_the_user(): void
    {
        $this->putJson('/api/me/ai-key', ['key' => self::KEY])->assertOk();

        $row = DB::table('claves_ia')->sole();
        $this->assertNotSame(self::KEY, $row->clave);
        $this->assertSame(self::KEY, Crypt::decryptString($row->clave));
        $this->assertSame($this->user->id, $row->user_id);
        $this->assertFalse($this->createTenant('otro')->run(fn () => DB::table('claves_ia')->exists()));
    }
    public function test_configuring_it_again_replaces_the_previous_one(): void
    {
        $this->putJson('/api/me/ai-key', ['key' => self::KEY])->assertOk();
        $this->putJson('/api/me/ai-key', ['key' => 'sk-ant-otra-clave-de-prueba'])->assertOk();

        $this->assertSame('sk-ant-otra-clave-de-prueba', AiKey::query()->sole()->clave);
    }
    public function test_the_user_can_remove_the_key(): void
    {
        $this->putJson('/api/me/ai-key', ['key' => self::KEY])->assertOk();

        $this->deleteJson('/api/me/ai-key')->assertNoContent();

        $this->getJson('/api/me/ai-key')->assertJsonPath('configured', false);
        $this->assertSame(0, AiKey::query()->count());
    }
    public function test_another_user_of_the_tenant_neither_sees_nor_removes_it(): void
    {
        $this->putJson('/api/me/ai-key', ['key' => self::KEY])->assertOk();

        Passport::actingAs(User::factory()->create());
        $this->getJson('/api/me/ai-key')->assertJsonPath('configured', false);
        $this->deleteJson('/api/me/ai-key')->assertNoContent();

        $this->assertSame($this->user->id, AiKey::query()->sole()->user_id);
    }
    public function test_the_key_is_required_and_must_look_like_one(): void
    {
        $this->putJson('/api/me/ai-key')->assertUnprocessable()->assertJsonStructure(['error' => ['details' => ['key']]]);
        $this->putJson('/api/me/ai-key', ['key' => 'corta'])->assertUnprocessable()->assertJsonStructure(['error' => ['details' => ['key']]]);
        $this->assertSame(0, AiKey::query()->count());
    }
}
