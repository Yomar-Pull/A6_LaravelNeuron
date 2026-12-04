<?php

namespace Tests\Feature\Agent;

use App\Models\Conversation;
use App\Models\Memory;
use App\Models\Tenant;
use App\Models\User;
use App\Neuron\Tools\SaveMemoryTool;
use Illuminate\Support\Collection;
use Laravel\Passport\Passport;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Testing\RequestRecord;
use NeuronAI\Tools\ToolCall;
use Tests\Concerns\InteractsWithTenants;
use Tests\Concerns\ReadsServerEvents;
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
    use InteractsWithTenants, ReadsServerEvents;

    private User $luis;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndEnterYomar();
        $this->luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->giveAiKey($this->luis);
        $this->conversation = Conversation::factory()->for($this->luis)->create();
        Passport::actingAs($this->luis);
    }

    public function test_the_agent_has_the_memory_tools_with_the_repositories_of_the_user(): void
    {
        $model = $this->fakeModel(new AssistantMessage('Hola.'));

        $this->chat($this->conversation, 'Hola');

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

        $this->chat($this->conversation, 'Recuerda que en web usamos tabs');

        $memory = Memory::query()->sole();
        $this->assertSame([$this->luis->id, 'web', 'En web usamos tabs para indentar.', $this->conversation->id],
            [$memory->user_id, $memory->repositorio, $memory->contenido, $memory->conversacion_id]);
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

        $this->chat($this->conversation, 'Recuerda que prefiero respuestas cortas');
        $this->chat($this->conversation, 'Recuérdalo otra vez');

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

        $this->chat($this->conversation, 'Recuerda algo de ajeno');
        // NeuronAI valida el enum del esquema (los repos del usuario) antes de ejecutar la herramienta.
        $this->assertStringContainsString('Parameter "repositorio" must be one of "api", "web"', $this->toolResultSentTo($model));
        $this->chat($this->conversation, 'Recuerda nada');
        $this->assertStringContainsString('MEMORIA_INVALIDA', $this->toolResultSentTo($model));

        $this->assertSame(0, Memory::query()->count());
    }

    public function test_a_memory_at_the_length_limit_is_saved_and_a_longer_one_goes_back_to_the_model(): void
    {
        $model = $this->fakeModel(
            $this->calls('guardar_memoria', ['contenido' => str_repeat('a', SaveMemoryTool::MAX_LENGTH + 1)]),
            new AssistantMessage('Es muy larga.'),
            $this->calls('guardar_memoria', ['contenido' => str_repeat('a', SaveMemoryTool::MAX_LENGTH)]),
            new AssistantMessage('Guardada.'),
        );

        $this->chat($this->conversation, 'Recuerda esto tan largo');
        $this->assertStringContainsString('MEMORIA_INVALIDA', $this->toolResultSentTo($model));
        $this->assertSame(0, Memory::query()->count());

        $this->chat($this->conversation, 'Recuerda esto que sí cabe');
        $this->assertSame(SaveMemoryTool::MAX_LENGTH, mb_strlen((string) Memory::query()->sole()->contenido));
    }

    public function test_a_memory_id_that_is_missing_or_not_a_number_goes_back_to_the_model(): void
    {
        $model = $this->fakeModel(
            $this->calls('leer_memoria', []),
            new AssistantMessage('Falta el id.'),
            $this->calls('leer_memoria', ['id' => 'la primera']),
            new AssistantMessage('Ese id no sirve.'),
        );

        $this->chat($this->conversation, 'Lee la memoria');
        $this->assertSame('Parameter "id" is required.', $this->toolResultSentTo($model));
        $this->chat($this->conversation, 'Lee la primera');
        $this->assertSame('Parameter "id" must be of type integer, string given.', $this->toolResultSentTo($model));
    }

    public function test_after_an_invalid_memory_the_corrected_one_is_saved_in_the_same_turn(): void
    {
        $model = $this->fakeModel(
            $this->calls('guardar_memoria', ['contenido' => '   ']),
            $this->calls('guardar_memoria', ['contenido' => 'Los commits van en español.']),
            new AssistantMessage('Guardado.'),
        );

        $this->chat($this->conversation, 'Recuerda que los commits van en español');

        $results = $this->toolResultsSentTo($model);
        $this->assertStringContainsString('MEMORIA_INVALIDA', $results[0]);
        $this->assertTrue(json_decode($results[1], true)['guardada']);
        $this->assertSame('Los commits van en español.', Memory::query()->sole()->contenido);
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

        $this->chat($this->conversation, '¿Cómo indento en web?');

        $results = $this->toolResultsSentTo($model);
        $this->assertSame([$tabs->id], array_column(json_decode($results[0], true)['memorias'], 'id'));
        $this->assertSame('En web usamos tabs para indentar.', json_decode($results[1], true)['memoria']['contenido']);
        $this->assertStringNotContainsString((string) $demo->contenido, implode('', $results));
    }

    public function test_the_memory_of_another_user_or_tenant_does_not_exist(): void
    {
        $demo = $this->memoryOf(User::query()->where('email', 'demo@example.com')->firstOrFail(), 'Lo de demo.');
        // Tres, para que el id de la última no exista en esta empresa.
        $foreign = Tenant::query()->findOrFail('otro-tenant')->run(
            fn () => Collection::times(3, fn () => $this->memoryOf(User::query()->firstOrFail(), 'Lo de otra empresa.'))->last()
        );
        $model = $this->fakeModel(
            $this->calls('leer_memoria', ['id' => $demo->id]),
            $this->calls('leer_memoria', ['id' => $foreign->id]),
            new AssistantMessage('No las encuentro.'),
        );

        $this->chat($this->conversation, 'Lee esas memorias');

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
