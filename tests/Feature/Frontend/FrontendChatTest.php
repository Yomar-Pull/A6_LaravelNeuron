<?php

namespace Tests\Feature\Frontend;

use App\Models\AiKey;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Testing\RequestRecord;
use NeuronAI\Tools\ToolCall;
use Tests\TestCase;

/**
 * POST /api/chat del frontend: la respuesta llega en server-sent events (`delta`, `approval`, `done`,
 * `error`). Lo que falla antes de empezar el stream es un error JSON con su `code`.
 *
 * Con los datos del seeder, luis tiene el agente coder y el repo web.
 */
class FrontendChatTest extends TestCase
{
    use RefreshDatabase;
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
        $this->assertSame(['done', ['conversationId' => $conversation->id]], end($events));
        $this->assertSame([$this->luis->id, $this->tenant->id, '¿A qué repositorios tengo acceso?'], [$conversation->user_id, $conversation->tenant_id, $conversation->titulo]);
    }
    public function test_a_message_with_the_conversation_id_continues_it(): void
    {
        $model = $this->fakeModel(new AssistantMessage('Anotado: te llamas Ana'), new AssistantMessage('Te llamas Ana'));
        $first = self::events($this->chat('Me llamo Ana'));
        $id = end($first)[1]['conversationId'];

        $second = self::events($this->chat('¿Cómo me llamo?', $id));

        $this->assertSame(['done', ['conversationId' => $id]], end($second));
        $this->assertSame(1, Conversation::withoutTenantScope()->count());
        $model->assertSent(fn (RequestRecord $record) => count($record->messages) === 3 && $record->messages[0]->getContent() === 'Me llamo Ana');
    }
    public function test_a_proposed_plan_ends_the_stream_with_the_approval_it_waits_for(): void
    {
        $plan = ['pipelineId' => 'web-1', 'stages' => [
            ['id' => 'web', 'prompt' => 'Actualiza el formulario', 'agent' => 'coder', 'repository' => 'web', 'dependsOn' => [], 'paths' => ['src/']],
        ]];
        $this->fakeModel(new ToolCallMessage(null, [new ToolCall('registrar_plan', 'call-1', $plan)]));

        $events = self::events($this->chat('Actualiza la web'));

        $approval = array_values(array_filter($events, fn (array $event) => $event[0] === 'approval'))[0][1];
        $this->assertSame(['call-1', 'registrar_plan', $plan], [$approval['approvals'][0]['id'], $approval['approvals'][0]['herramienta'], $approval['approvals'][0]['argumentos']]);
        $this->assertSame('done', end($events)[0]);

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
    private function chat(string $message, ?string $conversationId = null): TestResponse
    {
        return $this->postJson('/api/chat', ['message' => $message, 'conversationId' => $conversationId], ['X-Tenant' => 'yomar']);
    }
    /**
     * Los eventos del stream en orden, como los lee el frontend: bloques separados por una línea en blanco.
     *
     * @return list<array{string, array<string, mixed>}>
     */
    private static function events(TestResponse $response): array
    {
        $blocks = array_filter(explode("\n\n", $response->streamedContent()));

        return array_values(array_map(function (string $block) {
            preg_match('/^event: (.+)\ndata: (.+)$/', $block, $parts);

            return [$parts[1], json_decode($parts[2], true)];
        }, $blocks));
    }
}
