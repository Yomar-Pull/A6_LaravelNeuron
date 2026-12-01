<?php

namespace Tests\Feature\Frontend;

use App\Models\AiKey;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Las claves de IA del frontend (contrato de A5): cada usuario gestiona solo las suyas, se guardan
 * cifradas y la API nunca devuelve la clave, solo `maskedKey`. El orden de la lista es el orden en que
 * el agente las prueba.
 */
class FrontendApiKeysTest extends TestCase
{
    use RefreshDatabase;
    private const KEY = 'sk-ant-api03-clave-secreta-de-ana-cQAA';
    private Tenant $tenant;
    private User $ana;
    protected function setUp(): void
    {
        parent::setUp();
        $this->enableProviders('openai', 'ollama', 'openai_compatible');
        $this->tenant = Tenant::factory()->create(['slug' => 'yomar']);
        $this->ana = User::factory()->for($this->tenant)->create();
        Passport::actingAs($this->ana);
    }
    public function test_the_providers_are_the_enabled_ones(): void
    {
        $this->getJson('/api/providers', ['X-Tenant' => 'yomar'])
            ->assertOk()
            ->assertJsonPath('data.*.name', ['anthropic', 'openai', 'openai_compatible', 'ollama'])
            ->assertJsonPath('data.2', ['name' => 'openai_compatible', 'needsUrl' => true, 'defaultModel' => 'modelo-de-prueba']);
    }
    public function test_a_key_is_stored_encrypted_and_only_its_mask_comes_back(): void
    {
        $response = $this->postJson('/api/me/api-keys', ['provider' => 'anthropic', 'label' => 'Trabajo', 'key' => self::KEY], ['X-Tenant' => 'yomar'])
            ->assertCreated()
            ->assertJsonPath('data.provider', 'anthropic')
            ->assertJsonPath('data.label', 'Trabajo')
            ->assertJsonPath('data.maskedKey', 'sk-ant-…cQAA')
            ->assertJsonPath('data.isEnabled', true)
            ->assertJsonPath('data.isInvalid', false)
            ->assertJsonPath('data.category', 'PERSONAL');

        $this->assertStringNotContainsString(self::KEY, $response->getContent());
        $this->assertStringNotContainsString(self::KEY, $this->getJson('/api/me/api-keys', ['X-Tenant' => 'yomar'])->getContent());
        $row = DB::table('claves_ia')->sole();
        $this->assertSame(self::KEY, Crypt::decryptString($row->clave));
        $this->assertSame([$this->tenant->id, $this->ana->id], [$row->tenant_id, $row->user_id]);
    }
    public function test_the_list_shows_only_the_users_keys_in_the_order_the_agent_tries_them(): void
    {
        $first = $this->keyOf($this->ana, 'anthropic', 'Personal');
        $second = $this->keyOf($this->ana, 'openai', 'Respaldo');
        $this->keyOf(User::factory()->for($this->tenant)->create(), 'anthropic', 'Personal');

        $this->getJson('/api/me/api-keys', ['X-Tenant' => 'yomar'])
            ->assertOk()
            ->assertJsonPath('data.*.id', [$first->id, $second->id])
            ->assertJsonPath('meta.total', 2);
    }
    public function test_the_same_provider_and_label_twice_is_a_conflict(): void
    {
        $this->keyOf($this->ana, 'anthropic', 'Personal');

        $this->postJson('/api/me/api-keys', ['provider' => 'anthropic', 'label' => 'Personal', 'key' => self::KEY], ['X-Tenant' => 'yomar'])
            ->assertConflict()
            ->assertExactJson(['error' => ['code' => 'CONFLICT', 'message' => 'Ya tienes una clave de ese proveedor con esa etiqueta.']]);
        $this->postJson('/api/me/api-keys', ['provider' => 'anthropic', 'label' => 'Trabajo', 'key' => self::KEY], ['X-Tenant' => 'yomar'])->assertCreated();
    }
    public function test_the_provider_must_be_enabled_and_some_need_a_url(): void
    {
        $this->postJson('/api/me/api-keys', ['provider' => 'gemini', 'key' => self::KEY], ['X-Tenant' => 'yomar'])
            ->assertUnprocessable()->assertJsonPath('error.details.provider.0', 'The selected provider is invalid.');
        $this->postJson('/api/me/api-keys', ['provider' => 'openai_compatible', 'key' => self::KEY], ['X-Tenant' => 'yomar'])
            ->assertUnprocessable()->assertJsonStructure(['error' => ['details' => ['url']]]);
        $this->postJson('/api/me/api-keys', ['provider' => 'anthropic'], ['X-Tenant' => 'yomar'])
            ->assertUnprocessable()->assertJsonStructure(['error' => ['details' => ['key']]]);
        // Ollama no usa clave, solo la URL de su servidor.
        $this->postJson('/api/me/api-keys', ['provider' => 'ollama', 'url' => 'http://localhost:11434/api'], ['X-Tenant' => 'yomar'])
            ->assertCreated()->assertJsonPath('data.url', 'http://localhost:11434/api');
    }
    public function test_replacing_the_key_clears_the_invalid_mark_and_it_can_be_turned_off(): void
    {
        $key = $this->keyOf($this->ana, 'anthropic', 'Personal', ['invalida' => true]);

        $this->patchJson("/api/me/api-keys/{$key->id}", ['key' => 'sk-ant-nueva-clave-de-ana-0000'], ['X-Tenant' => 'yomar'])
            ->assertOk()->assertJsonPath('data.isInvalid', false);
        $this->patchJson("/api/me/api-keys/{$key->id}", ['isEnabled' => false, 'label' => 'Vieja'], ['X-Tenant' => 'yomar'])
            ->assertOk()->assertJsonPath('data.isEnabled', false)->assertJsonPath('data.label', 'Vieja');

        $this->assertSame('sk-ant-nueva-clave-de-ana-0000', $key->refresh()->clave);
    }
    public function test_the_key_of_another_member_or_tenant_does_not_exist(): void
    {
        $ofAnotherMember = $this->keyOf(User::factory()->for($this->tenant)->create(), 'anthropic', 'Personal');
        $otherTenant = Tenant::factory()->create();
        $ofAnotherTenant = $this->keyOf(User::factory()->for($otherTenant)->create(), 'anthropic', 'Personal');

        foreach ([$ofAnotherMember, $ofAnotherTenant] as $key) {
            $this->patchJson("/api/me/api-keys/{$key->id}", ['isEnabled' => false], ['X-Tenant' => 'yomar'])
                ->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
            $this->deleteJson("/api/me/api-keys/{$key->id}", [], ['X-Tenant' => 'yomar'])->assertNotFound();
        }
        $this->assertSame(2, AiKey::withoutTenantScope()->where('habilitada', true)->count());
    }
    public function test_the_user_deletes_their_key(): void
    {
        $key = $this->keyOf($this->ana, 'anthropic', 'Personal');

        $this->deleteJson("/api/me/api-keys/{$key->id}", [], ['X-Tenant' => 'yomar'])->assertNoContent();

        $this->assertModelMissing($key);
    }
    /** @param  array<string, mixed>  $attributes */
    private function keyOf(User $user, string $provider, string $label, array $attributes = []): AiKey
    {
        app(TenantContext::class)->set($user->tenant);
        $key = AiKey::forceCreate(['tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'proveedor' => $provider, 'etiqueta' => $label, 'clave' => self::KEY, ...$attributes]);
        app(TenantContext::class)->set($this->tenant);

        return $key;
    }
}
