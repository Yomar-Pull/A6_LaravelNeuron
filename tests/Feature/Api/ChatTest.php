<?php

namespace Tests\Feature\Api;

use App\Models\AgentMessage;
use App\Models\AiKey;
use App\Models\Conversation;
use App\Models\Memory;
use App\Models\PlanProposal;
use App\Models\Tenant;
use App\Models\User;
use App\Neuron\Agents\ConversationAgent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\Usage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Testing\RequestRecord;
use NeuronAI\Tools\ToolCall;
use Tests\Concerns\InteractsWithTenants;
use Tests\Concerns\ReadsServerEvents;
use Tests\TestCase;

/**
 * POST /api/chat del frontend: la respuesta llega en server-sent events (`delta`, `plan`, `done`,
 * `error`). Lo que falla antes de empezar el stream es un error JSON con su `code`.
 *
 * Con los datos del seeder, luis tiene el agente coder y el repo web.
 */
class ChatTest extends TestCase
{
    use InteractsWithTenants, ReadsServerEvents;
    private User $luis;
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndEnterYomar();
        $this->luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->giveAiKey($this->luis);
        Passport::actingAs($this->luis);
    }
    public function test_a_first_message_starts_a_conversation_and_streams_the_answer(): void
    {
        $this->fakeModel(new AssistantMessage('Tienes acceso a api y web.'))->setStreamChunkSize(8);

        $response = $this->send('¿A qué repositorios tengo acceso?')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/event-stream; charset=utf-8');

        $events = self::events($response);
        $deltas = array_values(array_filter($events, fn (array $event) => $event[0] === 'delta'));
        $this->assertGreaterThan(1, count($deltas));
        $this->assertSame('Tienes acceso a api y web.', implode('', array_map(fn (array $event) => $event[1]['text'], $deltas)));

        $conversation = Conversation::query()->sole();
        $this->assertSame(['done', ['conversationId' => $conversation->id, 'model' => 'fake', 'fallback' => false]], end($events));
        $this->assertSame([$this->luis->id, '¿A qué repositorios tengo acceso?'], [$conversation->user_id, $conversation->titulo]);
    }
    public function test_the_owner_of_a_conversation_cannot_be_chosen_by_the_client(): void
    {
        $this->fakeModel(new AssistantMessage('Hola'));
        $demo = User::query()->where('email', 'demo@example.com')->firstOrFail();

        self::events($this->postJson('/api/chat', ['message' => 'Hola', 'user_id' => $demo->id, 'tenant_id' => 'otro-tenant']));

        $this->assertSame($this->luis->id, Conversation::query()->sole()->user_id);
        $this->assertSame(0, Tenant::query()->findOrFail('otro-tenant')->run(fn () => Conversation::query()->count()));
    }
    public function test_other_conversations_of_the_same_user_do_not_wait(): void
    {
        $this->fakeModel(new AssistantMessage('Hola desde la otra'));
        [$busy, $other] = Conversation::factory()->count(2)->for($this->luis)->create();
        Cache::lock("agente.conversacion.{$busy->id}", 60)->get();

        $events = self::events($this->send('Hola', $other->id));

        $this->assertSame('done', end($events)[0]);
    }
    public function test_a_message_with_the_conversation_id_continues_it(): void
    {
        $model = $this->fakeModel(new AssistantMessage('Anotado: te llamas Ana'), new AssistantMessage('Te llamas Ana'));
        $first = self::events($this->send('Me llamo Ana'));
        $id = end($first)[1]['conversationId'];

        $second = self::events($this->send('¿Cómo me llamo?', $id));

        $this->assertSame(['done', ['conversationId' => $id, 'model' => 'fake', 'fallback' => false]], end($second));
        $this->assertSame(1, Conversation::query()->count());
        $model->assertSent(fn (RequestRecord $record) => count($record->messages) === 3 && $record->messages[0]->getContent() === 'Me llamo Ana');
    }
    public function test_a_proposed_plan_sends_its_id_before_the_end_of_the_stream(): void
    {
        $plan = ['pipelineId' => 'web-1', 'stages' => [
            ['id' => 'web', 'prompt' => 'Actualiza el formulario', 'agent' => 'coder', 'repository' => 'web', 'dependsOn' => [], 'paths' => ['src/']],
        ]];
        $this->fakeModel(new ToolCallMessage(null, [new ToolCall('registrar_plan', 'call-1', $plan)]));

        $events = self::events($this->send('Actualiza la web'));

        $proposal = PlanProposal::query()->sole();
        $this->assertSame(['call-1', $plan], [$proposal->accion_id, $proposal->plan]);
        $this->assertSame([['plan', ['id' => $proposal->id]], ['done', ['conversationId' => $proposal->conversacion_id, 'model' => 'fake', 'fallback' => false]]], array_slice($events, -2));
        // El chat muestra el plan entero, no un resumen.
        foreach (['web-1', 'Etapa 1: web', '**Agente:** coder', '**Repositorio:** web', '`src/`', '**Acceso:** leer y escribir', 'al aprobar el plan', 'Actualiza el formulario'] as $part) {
            $this->assertStringContainsString($part, self::answer($events));
        }
        // Al recargar, el plan sigue a la vista.
        $this->assertSame(self::answer($events), $this->getJson("/api/conversations/{$proposal->conversacion_id}/messages")->json('data.1.content'));
    }
    public function test_a_model_failure_after_the_stream_started_arrives_as_an_error_event_and_frees_the_conversation(): void
    {
        $model = $this->fakeModel();

        $events = self::events($this->send('Hola'));

        $conversation = Conversation::query()->sole();
        $this->assertSame(['error', ['code' => 'AI_PROVIDER_ERROR', 'message' => 'El agente no pudo completar la respuesta.', 'conversationId' => $conversation->id]], end($events));
        $model->addResponses(new AssistantMessage('Ahora sí'));
        $retry = self::events($this->send('Hola', $conversation->id));
        $this->assertSame('done', end($retry)[0]);
        // El mensaje que falló no quedó guardado: reintentarlo no lo duplica.
        $this->assertSame(['Hola', 'Ahora sí'], array_column($this->getJson("/api/conversations/{$conversation->id}/messages")->json('data'), 'content'));
    }
    public function test_a_cut_answer_continues_without_repeating_the_message_nor_its_actions(): void
    {
        $model = $this->fakeModel(new ToolCallMessage(null, [new ToolCall('guardar_memoria', 'call-1', ['contenido' => 'Le gusta el café'])]));
        self::events($this->send('Recuerda que me gusta el café'));
        $conversation = Conversation::query()->sole();
        // Si la herramienta corriera otra vez, la memoria volvería a existir.
        Memory::query()->sole()->delete();
        $model->addResponses(new AssistantMessage('Anotado.'));

        $events = self::events($this->resume($conversation)->assertOk());

        $this->assertSame('Anotado.', self::answer($events));
        $this->assertSame(['done', ['conversationId' => $conversation->id, 'model' => 'fake', 'fallback' => false]], end($events));
        $this->assertSame(0, Memory::query()->count());
        $this->assertSame(['Recuerda que me gusta el café', 'Anotado.'], array_column($this->getJson("/api/conversations/{$conversation->id}/messages")->json('data'), 'content'));
        $this->resume($conversation)->assertConflict()->assertJsonPath('error.code', 'NOTHING_TO_RESUME');
    }

    public function test_an_answer_whose_process_died_continues_when_its_lease_expires(): void
    {
        $model = $this->fakeModel();
        $model->addResponses(new AssistantMessage('Hola'));
        $conversation = Conversation::factory()->for($this->luis)->create();
        // Como un proceso que muere a mitad: la ejecución queda tomada y nadie la cierra.
        $agent = app(ConversationAgent::class)->forConversation($conversation);
        $dead = $agent->stream(new UserMessage('Hola'));
        $dead->current();

        $this->resume($conversation)->assertConflict()->assertJsonPath('error.code', 'CONVERSATION_BUSY');

        config(['agent.lease_seconds' => 1]);
        $expired = Conversation::factory()->for($this->luis)->create();
        $model->addResponses(new AssistantMessage('Hola'), new AssistantMessage('De vuelta'));
        $died = app(ConversationAgent::class)->forConversation($expired)->stream(new UserMessage('Hola'));
        $died->current();
        sleep(2);
        $this->assertSame('De vuelta', self::answer(self::events($this->resume($expired)->assertOk())));
    }

    public function test_a_cut_answer_is_still_shown_after_reloading_until_it_continues(): void
    {
        $model = $this->fakeModel();
        self::events($this->send('Hola'));
        $conversation = Conversation::query()->sole();
        $shown = fn () => array_map(fn (array $message) => [$message['role'], $message['content'], $message['status']], $this->getJson("/api/conversations/{$conversation->id}/messages")->json('data'));

        // El mensaje todavía no está en el historial, pero se ve.
        $this->assertSame([['user', 'Hola', 'COMPLETED'], ['assistant', '', 'FAILED']], $shown());
        $model->addResponses(new AssistantMessage('Hola, Luis'));
        self::events($this->resume($conversation));

        $this->assertSame([['user', 'Hola', 'COMPLETED'], ['assistant', 'Hola, Luis', 'COMPLETED']], $shown());
    }

    public function test_a_cut_answer_does_not_show_a_saved_message_twice(): void
    {
        $this->fakeModel(new ToolCallMessage(null, [new ToolCall('guardar_memoria', 'call-1', ['contenido' => 'Le gusta el café'])]));
        self::events($this->send('Recuerda que me gusta el café'));
        $conversation = Conversation::query()->sole();

        $messages = $this->getJson("/api/conversations/{$conversation->id}/messages")->json('data');

        $this->assertSame(['COMPLETED', 'FAILED'], array_column($messages, 'status'));
    }

    public function test_an_answer_in_progress_is_not_shown_as_cut(): void
    {
        $this->fakeModel(new AssistantMessage('Hola'));
        $conversation = Conversation::factory()->for($this->luis)->create();
        $running = app(ConversationAgent::class)->forConversation($conversation)->stream(new UserMessage('Hola'));
        $running->current();

        $this->assertSame([], $this->getJson("/api/conversations/{$conversation->id}/messages")->json('data'));
    }

    public function test_a_cut_answer_of_another_member_cannot_be_continued(): void
    {
        $demo = User::query()->where('email', 'demo@example.com')->firstOrFail();
        $model = $this->fakeModel(new AssistantMessage('no debería llegar'));

        $this->resume(Conversation::factory()->for($demo)->create())->assertNotFound();

        $model->assertNothingSent();
    }

    public function test_continuing_waits_for_the_answer_in_progress_and_frees_the_conversation(): void
    {
        $this->fakeModel(new AssistantMessage('Hola'));
        $conversation = Conversation::factory()->for($this->luis)->create();
        $lock = Cache::lock("agente.conversacion.{$conversation->id}", 60);
        $lock->get();
        $this->resume($conversation)->assertConflict()->assertJsonPath('error.code', 'CONVERSATION_BUSY');
        $lock->release();

        $this->resume($conversation)->assertConflict()->assertJsonPath('error.code', 'NOTHING_TO_RESUME');

        $events = self::events($this->send('Hola', $conversation->id));
        $this->assertSame('done', end($events)[0]);
    }

    public function test_without_an_ai_key_the_user_is_told_before_the_stream_and_no_conversation_is_left(): void
    {
        $model = $this->fakeModel(new AssistantMessage('no debería llegar'));
        AiKey::query()->where('user_id', $this->luis->id)->delete();

        $this->send('Hola')->assertUnprocessable()->assertJsonPath('error.code', 'NO_AI_CREDENTIALS');

        $this->assertSame(0, Conversation::query()->count());
        $model->assertNothingSent();

        // Con la clave configurada, el siguiente mensaje responde.
        $this->giveAiKey($this->luis);
        $events = self::events($this->send('Hola'));
        $this->assertSame('done', end($events)[0]);
    }
    public function test_a_conversation_still_answering_is_busy(): void
    {
        $conversation = Conversation::factory()->for($this->luis)->create();
        Cache::lock("agente.conversacion.{$conversation->id}", 60)->get();

        $this->send('Hola', $conversation->id)->assertConflict()->assertJsonPath('error.code', 'CONVERSATION_BUSY');
    }
    public function test_the_conversation_of_another_member_does_not_exist(): void
    {
        $demo = User::query()->where('email', 'demo@example.com')->firstOrFail();
        $conversation = Conversation::factory()->for($demo)->create();
        $model = $this->fakeModel(new AssistantMessage('no debería llegar'));

        $this->send('Hola', $conversation->id)->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');

        $model->assertNothingSent();
    }
    public function test_the_message_is_required(): void
    {
        $this->postJson('/api/chat', ['conversationId' => null])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonPath('error.details.message.0', 'The message field is required.');
    }
    /**
     * La memoria por chat de NeuronAI: cuando la conversación pasa la ventana de contexto, el modelo deja
     * de recibir lo más viejo, que queda archivado (no borrado). El frontend sigue mostrando todo.
     */
    public function test_a_long_conversation_stays_visible_while_the_model_only_gets_its_recent_part(): void
    {
        config(['agent.model.context_window' => 1000]);
        // El uso de tokens que reporta el modelo en cada respuesta: la tercera pasa la ventana.
        $model = $this->fakeModel(
            (new AssistantMessage('Respuesta 1'))->setUsage(new Usage(300, 20)),
            (new AssistantMessage('Respuesta 2'))->setUsage(new Usage(700, 20)),
            (new AssistantMessage('Respuesta 3'))->setUsage(new Usage(1200, 20)),
            (new AssistantMessage('Respuesta 4'))->setUsage(new Usage(400, 20)),
        );

        $first = self::events($this->send('Mensaje 1'));
        $id = end($first)[1]['conversationId'];
        foreach (['Mensaje 2', 'Mensaje 3', 'Mensaje 4'] as $message) {
            $this->assertSame('done', last(self::events($this->send($message, $id)))[0]);
        }

        // Lo más viejo quedó archivado en mensajes_agente, sin borrarse.
        $this->assertSame(8, AgentMessage::query()->where('thread_id', $id)->count());
        $this->assertGreaterThan(0, AgentMessage::query()->where('thread_id', $id)->whereNotNull('archived_at')->count());
        // El modelo ya no recibe el comienzo de la conversación.
        $lastRequest = last($model->getRecorded())->messages;
        $this->assertNotSame('Mensaje 1', $lastRequest[0]->getContent());
        $this->assertLessThan(7, count($lastRequest));
        // El frontend muestra la conversación completa, en orden.
        $this->getJson("/api/conversations/{$id}/messages")
            ->assertOk()
            ->assertJsonCount(8, 'data')
            ->assertJsonPath('data.0.content', 'Mensaje 1')
            ->assertJsonPath('data.7.content', 'Respuesta 4');
    }
    private function resume(Conversation $conversation): TestResponse
    {
        return $this->postJson("/api/conversations/{$conversation->id}/resume");
    }

    private function send(string $message, ?string $conversationId = null): TestResponse
    {
        return $this->postJson('/api/chat', ['message' => $message, 'conversationId' => $conversationId]);
    }
}
