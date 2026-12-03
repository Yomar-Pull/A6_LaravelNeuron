<?php

namespace Tests\Feature\Api;

use App\Models\AiKey;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Providers\Anthropic\Anthropic;
use ReflectionProperty;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Las claves de IA del frontend (contrato de A5): cada usuario gestiona solo las suyas, se guardan
 * cifradas y la API nunca devuelve la clave, solo `maskedKey`. El orden de la lista es el orden en que
 * el agente las prueba.
 */
class FrontendApiKeysTest extends TestCase
{
    use InteractsWithTenants;
    private const KEY = 'sk-ant-api03-clave-secreta-de-ana-cQAA';
    private Tenant $tenant;
    private User $ana;
    protected function setUp(): void
    {
        parent::setUp();
        $this->enableProviders('openai', 'ollama', 'openai_compatible');
        $this->tenant = $this->enterTenant($this->createTenant('yomar'));
        $this->ana = User::factory()->create();
        Passport::actingAs($this->ana);
    }
    public function test_the_providers_are_the_enabled_ones(): void
    {
        $this->getJson('/api/providers')
            ->assertOk()
            ->assertJsonPath('data.*.name', ['anthropic', 'openai', 'openai_compatible', 'ollama'])
            ->assertJsonPath('data.2', ['name' => 'openai_compatible', 'needsUrl' => true, 'defaultModel' => 'modelo-de-prueba']);
    }
    public function test_a_key_is_stored_encrypted_and_only_its_mask_comes_back(): void
    {
        $response = $this->postJson('/api/me/api-keys', ['provider' => 'anthropic', 'label' => 'Trabajo', 'key' => self::KEY])
            ->assertCreated()
            ->assertJsonPath('data.provider', 'anthropic')
            ->assertJsonPath('data.label', 'Trabajo')
            ->assertJsonPath('data.maskedKey', 'sk-ant-…cQAA')
            ->assertJsonPath('data.isEnabled', true)
            ->assertJsonPath('data.isInvalid', false)
            ->assertJsonPath('data.category', 'PERSONAL');

        $this->assertStringNotContainsString(self::KEY, $response->getContent());
        $this->assertStringNotContainsString(self::KEY, $this->getJson('/api/me/api-keys')->getContent());
        $row = DB::table('claves_ia')->sole();
        $this->assertSame(self::KEY, Crypt::decryptString($row->clave));
        $this->assertSame($this->ana->id, $row->user_id);
    }
    public function test_the_list_shows_only_the_users_keys_in_the_order_the_agent_tries_them(): void
    {
        $first = $this->keyOf($this->ana, 'anthropic', 'Personal');
        $second = $this->keyOf($this->ana, 'openai', 'Respaldo');
        $this->keyOf(User::factory()->create(), 'anthropic', 'Personal');

        $this->getJson('/api/me/api-keys')
            ->assertOk()
            ->assertJsonPath('data.*.id', [$first->id, $second->id])
            ->assertJsonPath('meta.total', 2);
    }
    public function test_the_same_provider_and_label_twice_is_a_conflict(): void
    {
        $this->keyOf($this->ana, 'anthropic', 'Personal');

        $this->postJson('/api/me/api-keys', ['provider' => 'anthropic', 'label' => 'Personal', 'key' => self::KEY])
            ->assertConflict()
            ->assertExactJson(['error' => ['code' => 'CONFLICT', 'message' => 'Ya tienes una clave de ese proveedor con esa etiqueta.']]);
        $this->postJson('/api/me/api-keys', ['provider' => 'anthropic', 'label' => 'Trabajo', 'key' => self::KEY])->assertCreated();
    }
    public function test_the_provider_must_be_enabled_and_some_need_a_url(): void
    {
        $this->postJson('/api/me/api-keys', ['provider' => 'gemini', 'key' => self::KEY])
            ->assertUnprocessable()->assertJsonPath('error.details.provider.0', 'The selected provider is invalid.');
        $this->postJson('/api/me/api-keys', ['provider' => 'openai_compatible', 'key' => self::KEY])
            ->assertUnprocessable()->assertJsonStructure(['error' => ['details' => ['url']]]);
        $this->postJson('/api/me/api-keys', ['provider' => 'anthropic'])
            ->assertUnprocessable()->assertJsonStructure(['error' => ['details' => ['key']]]);
        // Ollama no usa clave, solo la URL de su servidor.
        $this->postJson('/api/me/api-keys', ['provider' => 'ollama', 'url' => 'http://localhost:11434/api'])
            ->assertCreated()->assertJsonPath('data.url', 'http://localhost:11434/api');
    }
    public function test_a_provider_sent_as_a_list_is_a_validation_error(): void
    {
        $this->postJson('/api/me/api-keys', ['provider' => ['anthropic'], 'key' => self::KEY])
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['provider']]]);
    }

    public function test_a_url_is_refused_when_the_provider_does_not_need_it_or_it_is_not_http(): void
    {
        $key = $this->keyOf($this->ana, 'anthropic', 'Personal');
        $ollama = $this->keyOf($this->ana, 'ollama', 'Local', ['url' => 'http://localhost:11434/api']);

        $this->postJson('/api/me/api-keys', ['provider' => 'anthropic', 'label' => 'Otra', 'key' => self::KEY, 'url' => 'http://169.254.169.254'])
            ->assertUnprocessable()->assertJsonStructure(['error' => ['details' => ['url']]]);
        $this->patchJson("/api/me/api-keys/{$key->id}", ['url' => 'http://169.254.169.254'])
            ->assertUnprocessable()->assertJsonStructure(['error' => ['details' => ['url']]]);
        $this->postJson('/api/me/api-keys', ['provider' => 'ollama', 'url' => 'ftp://localhost/api'])
            ->assertUnprocessable()->assertJsonStructure(['error' => ['details' => ['url']]]);
        $this->patchJson("/api/me/api-keys/{$ollama->id}", ['url' => null])
            ->assertUnprocessable()->assertJsonStructure(['error' => ['details' => ['url']]]);

        $this->assertNull($key->refresh()->url);
        $this->assertSame('http://localhost:11434/api', $ollama->refresh()->url);
        $this->assertDatabaseCount('claves_ia', 2);
        // Un formulario que envía el campo vacío sigue funcionando.
        $this->patchJson("/api/me/api-keys/{$key->id}", ['label' => 'Nueva', 'url' => null])->assertOk();
    }

    public function test_a_url_already_saved_is_not_used_when_the_provider_does_not_need_it(): void
    {
        config(['agent.model.base_url' => 'https://proveedor.test/v1']);
        $key = $this->keyOf($this->ana, 'anthropic', 'Personal', ['url' => 'http://169.254.169.254']);

        $provider = app(AIProviderInterface::class, ['aiKey' => $key]);

        $this->assertSame('https://proveedor.test/v1', (new ReflectionProperty(Anthropic::class, 'baseUri'))->getValue($provider));
    }

    public function test_replacing_the_key_clears_the_invalid_mark_and_it_can_be_turned_off(): void
    {
        $key = $this->keyOf($this->ana, 'anthropic', 'Personal', ['invalida' => true]);

        $this->patchJson("/api/me/api-keys/{$key->id}", ['key' => 'sk-ant-nueva-clave-de-ana-0000'])
            ->assertOk()->assertJsonPath('data.isInvalid', false);
        $this->patchJson("/api/me/api-keys/{$key->id}", ['isEnabled' => false, 'label' => 'Vieja'])
            ->assertOk()->assertJsonPath('data.isEnabled', false)->assertJsonPath('data.label', 'Vieja');

        $this->assertSame('sk-ant-nueva-clave-de-ana-0000', $key->refresh()->clave);
    }
    public function test_the_key_of_another_member_or_tenant_does_not_exist(): void
    {
        $ofAnotherMember = $this->keyOf(User::factory()->create(), 'anthropic', 'Personal');
        // En la base de otra empresa, con un id que aquí no existe.
        $ofAnotherTenant = $this->createTenant('otro')->run(function () {
            $user = User::factory()->create();

            return collect(range(1, 5))->map(fn (int $n) => $this->keyOf($user, 'anthropic', "Clave {$n}"))->last();
        });

        foreach ([$ofAnotherMember, $ofAnotherTenant] as $key) {
            $this->patchJson("/api/me/api-keys/{$key->id}", ['isEnabled' => false])
                ->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
            $this->deleteJson("/api/me/api-keys/{$key->id}")->assertNotFound();
        }
        $this->assertSame(1, AiKey::query()->where('habilitada', true)->count());
        $this->assertSame(5, Tenant::query()->findOrFail('otro')->run(fn () => AiKey::query()->where('habilitada', true)->count()));
    }
    public function test_the_user_deletes_their_key(): void
    {
        $key = $this->keyOf($this->ana, 'anthropic', 'Personal');

        $this->deleteJson("/api/me/api-keys/{$key->id}")->assertNoContent();

        $this->assertModelMissing($key);
    }
    /** @param  array<string, mixed>  $attributes */
    private function keyOf(User $user, string $provider, string $label, array $attributes = []): AiKey
    {
        $key = AiKey::forceCreate(['user_id' => $user->id, 'proveedor' => $provider, 'etiqueta' => $label, 'clave' => self::KEY, ...$attributes]);

        return $key;
    }
}
