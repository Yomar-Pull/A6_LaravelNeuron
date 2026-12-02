<?php

namespace Tests\Feature\Frontend;

use App\Models\AgentMessage;
use App\Models\AiKey;
use App\Models\Conversation;
use App\Models\PlanProposal;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\Usage;
use NeuronAI\Testing\RequestRecord;
use NeuronAI\Tools\ToolCall;
use Tests\TestCase;

/**
 * POST /api/chat del frontend: la respuesta llega en server-sent events (`delta`, `plan`, `done`,
 * `error`). Lo que falla antes de empezar el stream es un error JSON con su `code`.
 *
 * Con los datos del seeder, luis tiene el agente coder y el repo web.
 */
class FrontendChatTest extends TestCase
{
    use ReadsServerEvents, RefreshDatabase;
    private Tenant $tenant;
    private User $luis;
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->tenant = Tenant::query()->where('slug', 'yomar')->firstOrFail();
        $this->luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->giveAiKey($this->luis);
        Passport::actingAs($this->luis);
    }
    public function test_a_first_message_starts_a_conversation_and_streams_the_answer(): void
    {
        $this->fakeModel(new AssistantMessage('Tienes acceso a api y web.'))->setStreamChunkSize(8);

        $response = $this->chat('¿A qué repositorios tengo acceso?')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/event-stream; charset=utf-8');

        $events = self::events($response);
        $deltas = array_values(array_filter($events, fn (array $event) => $event[0] === 'delta'));
        $this->assertGreaterThan(1, count($deltas));
        $this->assertSame('Tienes acceso a api y web.', implode('', array_map(fn (array $event) => $event[1]['text'], $deltas)));

        $conversation = Conversation::withoutTenantScope()->sole();
        $this->assertSame(['done', ['conversationId' => $conversation->id, 'model' => 'fake', 'fallback' => false]], end($events));
        $this->assertSame([$this->luis->id, $this->tenant->id, '¿A qué repositorios tengo acceso?'], [$conversation->user_id, $conversation->tenant_id, $conversation->titulo]);
    }
    public function test_a_message_with_the_conversation_id_continues_it(): void
    {
        $model = $this->fakeModel(new AssistantMessage('Anotado: te llamas Ana'), new AssistantMessage('Te llamas Ana'));
        $first = self::events($this->chat('Me llamo Ana'));
        $id = end($first)[1]['conversationId'];

        $second = self::events($this->chat('¿Cómo me llamo?', $id));

        $this->assertSame(['done', ['conversationId' => $id, 'model' => 'fake', 'fallback' => false]], end($second));
        $this->assertSame(1, Conversation::withoutTenantScope()->count());
        $model->assertSent(fn (RequestRecord $record) => count($record->messages) === 3 && $record->messages[0]->getContent() === 'Me llamo Ana');
    }
    public function test_a_proposed_plan_sends_its_id_before_the_end_of_the_stream(): void
    {
        $plan = ['pipelineId' => 'web-1', 'stages' => [
            ['id' => 'web', 'prompt' => 'Actualiza el formulario', 'agent' => 'coder', 'repository' => 'web', 'dependsOn' => [], 'paths' => ['src/']],
        ]];
        $this->fakeModel(new ToolCallMessage(null, [new ToolCall('registrar_plan', 'call-1', $plan)]));

        $events = self::events($this->chat('Actualiza la web'));

        $proposal = PlanProposal::withoutTenantScope()->sole();
        $this->assertSame(['call-1', $plan], [$proposal->accion_id, $proposal->plan]);
        $this->assertSame([['plan', ['id' => $proposal->id]], ['done', ['conversationId' => $proposal->conversacion_id, 'model' => 'fake', 'fallback' => false]]], array_slice($events, -2));

        // Mientras espera la decisión, un mensaje nuevo se rechaza antes de empezar el stream.
        $this->chat('Otra cosa', end($events)[1]['conversationId'])->assertConflict()->assertJsonPath('error.code', 'AWAITING_APPROVAL');
    }
    public function test_a_model_failure_after_the_stream_started_arrives_as_an_error_event_and_frees_the_conversation(): void
    {
        $model = $this->fakeModel();

        $events = self::events($this->chat('Hola'));

        $this->assertSame(['error', ['code' => 'AI_PROVIDER_ERROR', 'message' => 'El agente no pudo completar la respuesta.']], end($events));
        $model->addResponses(new AssistantMessage('Ahora sí'));
        $retry = self::events($this->chat('Hola de nuevo', Conversation::withoutTenantScope()->sole()->id));
        $this->assertSame('done', end($retry)[0]);
    }
    public function test_without_an_ai_key_the_user_is_told_before_the_stream_and_no_conversation_is_left(): void
    {
        $model = $this->fakeModel(new AssistantMessage('no debería llegar'));
        AiKey::withoutTenantScope()->where('user_id', $this->luis->id)->delete();

        $this->chat('Hola')->assertUnprocessable()->assertJsonPath('error.code', 'NO_AI_CREDENTIALS');

        $this->assertSame(0, Conversation::withoutTenantScope()->count());
        $model->assertNothingSent();
    }
    public function test_a_conversation_still_answering_is_busy(): void
    {
        $conversation = Conversation::factory()->for($this->tenant)->for($this->luis)->create();
        Cache::lock("agente.conversacion.{$conversation->id}", 60)->get();

        $this->chat('Hola', $conversation->id)->assertConflict()->assertJsonPath('error.code', 'CONVERSATION_BUSY');
    }
    public function test_the_conversation_of_another_member_does_not_exist(): void
    {
        $demo = User::query()->where('email', 'demo@example.com')->firstOrFail();
        $conversation = Conversation::factory()->for($this->tenant)->for($demo)->create();
        $model = $this->fakeModel(new AssistantMessage('no debería llegar'));

        $this->chat('Hola', $conversation->id)->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');

        $model->assertNothingSent();
    }
    public function test_the_message_is_required(): void
    {
        $this->postJson('/api/chat', ['conversationId' => null], ['X-Tenant' => 'yomar'])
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

        $first = self::events($this->chat('Mensaje 1'));
        $id = end($first)[1]['conversationId'];
        foreach (['Mensaje 2', 'Mensaje 3', 'Mensaje 4'] as $message) {
            $this->assertSame('done', last(self::events($this->chat($message, $id)))[0]);
        }

        // Lo más viejo quedó archivado en mensajes_agente, sin borrarse.
        $this->assertSame(8, AgentMessage::withoutTenantScope()->where('thread_id', $id)->count());
        $this->assertGreaterThan(0, AgentMessage::withoutTenantScope()->where('thread_id', $id)->whereNotNull('archived_at')->count());
        // El modelo ya no recibe el comienzo de la conversación.
        $lastRequest = last($model->getRecorded())->messages;
        $this->assertNotSame('Mensaje 1', $lastRequest[0]->getContent());
        $this->assertLessThan(7, count($lastRequest));
        // El frontend muestra la conversación completa, en orden.
        $this->getJson("/api/conversations/{$id}/messages", ['X-Tenant' => 'yomar'])
            ->assertOk()
            ->assertJsonCount(8, 'data')
            ->assertJsonPath('data.0.content', 'Mensaje 1')
            ->assertJsonPath('data.7.content', 'Respuesta 4');
    }
    private function chat(string $message, ?string $conversationId = null): TestResponse
    {
        return $this->postJson('/api/chat', ['message' => $message, 'conversationId' => $conversationId], ['X-Tenant' => 'yomar']);
    }
}
