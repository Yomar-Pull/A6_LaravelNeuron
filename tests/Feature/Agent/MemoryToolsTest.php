<?php

namespace Tests\Feature\Agent;

use App\Models\Conversation;
use App\Models\Memory;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Testing\RequestRecord;
use NeuronAI\Tools\ToolCall;
use Tests\TestCase;

/**
 * T07: las herramientas de memoria del agente (guardar_memoria, buscar_memoria, leer_memoria). Trabajan
 * siempre sobre las memorias del usuario de la conversación, nunca de otro usuario o tenant, y solo con
 * repositorios de su catálogo.
 *
 * Con los datos del seeder, luis tiene los repos api y web; demo solo api.
 */
class MemoryToolsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $luis;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->tenant = Tenant::query()->where('slug', 'yomar')->firstOrFail();
        app(TenantContext::class)->set($this->tenant);
        $this->luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->giveAiKey($this->luis);
        $this->conversation = Conversation::factory()->for($this->tenant)->for($this->luis)->create();
        Passport::actingAs($this->luis);
    }

    public function test_the_agent_has_the_memory_tools_with_the_repositories_of_the_user(): void
    {
        $model = $this->fakeModel(new AssistantMessage('Hola.'));

        $this->send('Hola')->assertOk();

        $model->assertSent(function (RequestRecord $record) {
            $tools = collect($record->tools)->keyBy(fn ($tool) => $tool->getName());

            return $tools->keys()->sort()->values()->all() === ['buscar_memoria', 'guardar_memoria', 'leer_memoria', 'registrar_plan']
                && $tools['guardar_memoria']->getInputSchema()['properties']['repositorio']['enum'] === ['api', 'web'];
        });
    }

    public function test_remember_that_saves_a_memory_of_the_user_in_the_conversation(): void
    {
        $model = $this->fakeModel(
            $this->calls('guardar_memoria', ['contenido' => '  En  web usamos tabs para indentar. ', 'repositorio' => 'web']),
            new AssistantMessage('Lo recordaré.'),
        );

        $this->send('Recuerda que en web usamos tabs')->assertOk();

        $memory = Memory::query()->sole();
        $this->assertSame([$this->luis->id, $this->tenant->id, 'web', 'En web usamos tabs para indentar.', $this->conversation->id],
            [$memory->user_id, $memory->tenant_id, $memory->repositorio, $memory->contenido, $memory->conversacion_id]);
        $this->assertTrue(json_decode($this->toolResultSentTo($model), true)['guardada']);
    }

    public function test_saving_the_same_memory_twice_keeps_one(): void
    {
        $this->fakeModel(
            $this->calls('guardar_memoria', ['contenido' => 'Prefiero respuestas cortas.']),
            new AssistantMessage('Listo.'),
            $this->calls('guardar_memoria', ['contenido' => 'Prefiero respuestas cortas.']),
            new AssistantMessage('Ya lo sabía.'),
        );

        $this->send('Recuerda que prefiero respuestas cortas')->assertOk();
        $this->send('Recuérdalo otra vez')->assertOk();

        $this->assertSame(1, Memory::query()->count());
    }

    public function test_a_repository_out_of_the_catalog_or_an_empty_memory_goes_back_to_the_model(): void
    {
        $model = $this->fakeModel(
            $this->calls('guardar_memoria', ['contenido' => 'Algo de ajeno', 'repositorio' => 'ajeno']),
            new AssistantMessage('No tienes ese repositorio.'),
            $this->calls('guardar_memoria', ['contenido' => '   ']),
            new AssistantMessage('No hay nada que guardar.'),
        );

        $this->send('Recuerda algo de ajeno')->assertOk();
        // NeuronAI valida el enum del esquema (los repos del usuario) antes de ejecutar la herramienta.
        $this->assertStringContainsString('Parameter "repositorio" must be one of "api", "web"', $this->toolResultSentTo($model));
        $this->send('Recuerda nada')->assertOk();
        $this->assertStringContainsString('MEMORIA_INVALIDA', $this->toolResultSentTo($model));

        $this->assertSame(0, Memory::query()->count());
    }

    public function test_search_finds_only_the_memories_of_the_user_and_read_returns_one_whole(): void
    {
        $tabs = $this->memoryOf($this->luis, 'En web usamos tabs para indentar.', 'web');
        $this->memoryOf($this->luis, 'Los commits van en español.');
        $demo = $this->memoryOf(User::query()->where('email', 'demo@example.com')->firstOrFail(), 'Demo también usa tabs.');
        $model = $this->fakeModel(
            $this->calls('buscar_memoria', ['consulta' => 'tabs']),
            $this->calls('leer_memoria', ['id' => $tabs->id]),
            new AssistantMessage('En web usas tabs.'),
        );

        $this->send('¿Cómo indento en web?')->assertOk();

        $results = $this->toolResultsSentTo($model);
        $this->assertSame([$tabs->id], array_column(json_decode($results[0], true)['memorias'], 'id'));
        $this->assertSame('En web usamos tabs para indentar.', json_decode($results[1], true)['memoria']['contenido']);
        $this->assertStringNotContainsString((string) $demo->contenido, implode('', $results));
    }

    public function test_the_memory_of_another_user_or_tenant_does_not_exist(): void
    {
        $demo = $this->memoryOf(User::query()->where('email', 'demo@example.com')->firstOrFail(), 'Lo de demo.');
        $other = Tenant::query()->where('slug', 'otro-tenant')->firstOrFail();
        app(TenantContext::class)->set($other);
        $foreign = Memory::forceCreate(['user_id' => User::query()->where('email', 'otro@example.com')->firstOrFail()->id, 'contenido' => 'Lo de otro tenant.']);
        app(TenantContext::class)->set($this->tenant);
        $model = $this->fakeModel(
            $this->calls('leer_memoria', ['id' => $demo->id]),
            $this->calls('leer_memoria', ['id' => $foreign->id]),
            new AssistantMessage('No las encuentro.'),
        );

        $this->send('Lee esas memorias')->assertOk();

        $results = $this->toolResultsSentTo($model);
        $this->assertStringContainsString('MEMORIA_NO_EXISTE', $results[0]);
        $this->assertStringContainsString('MEMORIA_NO_EXISTE', $results[1]);
    }

    private function memoryOf(User $user, string $content, ?string $repository = null): Memory
    {
        return Memory::forceCreate(['user_id' => $user->id, 'contenido' => $content, 'repositorio' => $repository]);
    }

    /** @param  array<string, mixed>  $inputs */
    private function calls(string $tool, array $inputs): ToolCallMessage
    {
        return new ToolCallMessage(null, [new ToolCall($tool, 'call-'.uniqid(), $inputs)]);
    }

    private function send(string $message): TestResponse
    {
        return $this->postJson("/api/v1/tenants/yomar/conversaciones/{$this->conversation->id}/mensajes", ['mensaje' => $message]);
    }

    /** El resultado de la última herramienta que recibió el modelo. */
    private function toolResultSentTo(FakeAIProvider $model): string
    {
        $results = $this->toolResultsSentTo($model);

        return (string) end($results);
    }

    /** @return list<string> los resultados de herramienta que recibió el modelo en su última llamada, en orden */
    private function toolResultsSentTo(FakeAIProvider $model): array
    {
        $messages = last($model->getRecorded())->messages;
        $results = array_values(array_filter($messages, fn ($message) => $message instanceof ToolResultMessage));

        return array_map(fn (ToolResultMessage $result) => (string) $result->getToolCalls()[0]->getResult(), $results);
    }
}
