<?php

namespace Tests\Feature\Agent;

use App\Models\AiKey;
use App\Models\AiProvider;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Testing\FakeAIProvider;
use Tests\TestCase;

/**
 * El catálogo de proveedores de IA está en la base (proveedores_ia), no en el código ni en el .env: lo
 * que se habilita con `php artisan ia:proveedores` aparece en GET /api/providers y el frontend lo
 * muestra sin cambios. Cada clave puede elegir su modelo.
 */
class AiProviderCatalogTest extends TestCase
{
    use RefreshDatabase;
    private User $user;
    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->for(Tenant::factory()->create(['slug' => 'yomar']))->create();
        Passport::actingAs($this->user);
    }
    public function test_the_catalog_comes_with_the_common_providers_and_only_anthropic_enabled(): void
    {
        $this->assertSame(['anthropic'], AiProvider::query()->enabled()->pluck('nombre')->all());
        $this->assertEqualsCanonicalizing(
            ['anthropic', 'openai', 'gemini', 'mistral', 'deepseek', 'grok', 'cohere', 'huggingface', 'zai', 'alibaba', 'openrouter', 'groq', 'together', 'openai_compatible', 'azure_openai', 'ollama'],
            AiProvider::query()->pluck('nombre')->all(),
        );
    }
    public function test_a_provider_enabled_with_the_command_reaches_the_frontend_without_code_changes(): void
    {
        $this->getJson('/api/providers', ['X-Tenant' => 'yomar'])->assertJsonMissing(['name' => 'openrouter']);

        $this->artisan('ia:proveedores', ['nombre' => 'openrouter', '--modelo' => 'un-modelo/con-herramientas', '--habilitar' => true])->assertSuccessful();

        $this->getJson('/api/providers', ['X-Tenant' => 'yomar'])
            ->assertOk()
            ->assertJsonFragment(['name' => 'openrouter', 'needsUrl' => false, 'defaultModel' => 'un-modelo/con-herramientas']);

        $this->artisan('ia:proveedores', ['nombre' => 'openrouter', '--deshabilitar' => true])->assertSuccessful();
        $this->getJson('/api/providers', ['X-Tenant' => 'yomar'])->assertJsonMissing(['name' => 'openrouter']);
    }
    public function test_a_new_gateway_is_added_as_a_provider_of_its_own(): void
    {
        $this->artisan('ia:proveedores', ['nombre' => 'mi-gateway', '--conector' => 'openai_compatible', '--url' => 'https://llm.interno.test/v1', '--modelo' => 'interno', '--habilitar' => true])
            ->assertSuccessful();

        $this->getJson('/api/providers', ['X-Tenant' => 'yomar'])->assertJsonFragment(['name' => 'mi-gateway', 'needsUrl' => false]);
        // La URL viene del catálogo: la clave no tiene que traerla.
        $this->postJson('/api/me/api-keys', ['provider' => 'mi-gateway', 'label' => 'Trabajo', 'key' => 'sk-interna-0000000'], ['X-Tenant' => 'yomar'])
            ->assertCreated()
            ->assertJsonPath('data.provider', 'mi-gateway');
    }
    public function test_the_command_refuses_an_unknown_connector_or_enabling_without_a_model(): void
    {
        $this->artisan('ia:proveedores', ['nombre' => 'raro', '--conector' => 'no-existe'])->assertFailed();
        $this->artisan('ia:proveedores', ['nombre' => 'gemini', '--habilitar' => true])->assertFailed();

        $this->assertNull(AiProvider::query()->where('nombre', 'raro')->first());
        $this->assertFalse(AiProvider::query()->where('nombre', 'gemini')->value('habilitado'));
    }
    public function test_keys_only_for_enabled_providers_and_a_url_only_when_the_provider_has_none(): void
    {
        $this->postJson('/api/me/api-keys', ['provider' => 'gemini', 'key' => 'clave-de-gemini-000'], ['X-Tenant' => 'yomar'])
            ->assertUnprocessable()->assertJsonStructure(['error' => ['details' => ['provider']]]);

        $this->enableProviders('openai_compatible', 'openrouter');
        $this->postJson('/api/me/api-keys', ['provider' => 'openai_compatible', 'key' => 'clave-000000000'], ['X-Tenant' => 'yomar'])
            ->assertUnprocessable()->assertJsonStructure(['error' => ['details' => ['url']]]);
        $this->postJson('/api/me/api-keys', ['provider' => 'openrouter', 'key' => 'sk-or-000000000'], ['X-Tenant' => 'yomar'])
            ->assertCreated();
    }
    public function test_a_key_with_its_own_model_is_called_with_it(): void
    {
        $this->enableProviders('openrouter');
        $id = $this->postJson('/api/me/api-keys', ['provider' => 'openrouter', 'label' => 'Rápido', 'key' => 'sk-or-000000000', 'model' => 'un-modelo-rapido'], ['X-Tenant' => 'yomar'])
            ->assertCreated()
            ->assertJsonPath('data.model', 'un-modelo-rapido')
            ->json('data.id');
        $models = [];
        $this->app->bind(AIProviderInterface::class, function ($app, array $parameters) use (&$models) {
            $models[] = $parameters['aiKey']->modelo;

            return new FakeAIProvider(new AssistantMessage('Hola'));
        });

        $this->postJson('/api/chat', ['message' => 'Hola', 'conversationId' => null], ['X-Tenant' => 'yomar'])->assertOk()->streamedContent();
        $this->patchJson("/api/me/api-keys/{$id}", ['model' => null], ['X-Tenant' => 'yomar'])->assertOk()->assertJsonPath('data.model', null);

        $this->assertSame(['un-modelo-rapido'], $models);
    }
    public function test_the_keys_of_a_disabled_provider_are_not_used(): void
    {
        $this->enableProviders('openrouter');
        AiKey::forceCreate(['tenant_id' => $this->user->tenant_id, 'user_id' => $this->user->id, 'proveedor' => 'openrouter', 'clave' => 'sk-or-000000000']);
        $this->artisan('ia:proveedores', ['nombre' => 'openrouter', '--deshabilitar' => true])->assertSuccessful();

        $this->postJson('/api/chat', ['message' => 'Hola', 'conversationId' => null], ['X-Tenant' => 'yomar'])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'NO_AI_CREDENTIALS');
    }
}
