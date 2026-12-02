<?php

namespace Tests\Feature\Frontend;

use App\Models\AiKey;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Agent\AiHttpClient;
use App\Services\Agent\ThinkingTags;
use App\Services\Agent\TurnStops;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ContentBlocks\ReasoningContent;
use NeuronAI\Chat\Messages\ContentBlocks\TextContent;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Exceptions\HttpException;
use NeuronAI\HttpClient\HttpRequest;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Tools\ToolCall;
use Tests\TestCase;

/** Lo que el chat muestra mientras trabaja (pensamientos, pasos) y cómo se detiene. */
class FrontendChatProgressTest extends TestCase
{
    use ReadsServerEvents, RefreshDatabase;

    private User $luis;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->giveAiKey($this->luis);
        Passport::actingAs($this->luis);
    }

    public function test_the_thoughts_arrive_apart_from_the_answer(): void
    {
        $this->fakeModel(new AssistantMessage([new ReasoningContent('Reviso permisos.'), new TextContent('<thinking>Un paso más.</thinking>Tienes api.')]))->setStreamChunkSize(3);

        $events = self::events($this->chat('Hola'));

        $this->assertSame('start', $events[0][0]);
        $this->assertSame('Reviso permisos.Un paso más.', self::text($events, 'thinking'));
        $this->assertSame('Tienes api.', self::text($events, 'delta'));
    }

    public function test_text_that_only_looks_like_the_start_of_a_tag_is_not_lost(): void
    {
        $tags = new ThinkingTags;

        $this->assertSame([['delta', 'a '], ['delta', '<th b '], ['delta', '<thin']], [...$tags->feed('a <th'), ...$tags->feed(' b <thin'), ...$tags->flush()]);
    }

    public function test_a_rejected_plan_is_shown_as_a_step_with_its_reason(): void
    {
        $plan = ['pipelineId' => 'x', 'stages' => [['id' => 'a', 'prompt' => 'Haz algo', 'agent' => 'coder', 'repository' => 'ajeno', 'dependsOn' => [], 'paths' => ['src/']]]];
        $this->fakeModel(new ToolCallMessage(null, [new ToolCall('registrar_plan', 'c1', $plan)]), new AssistantMessage('No puedo.'));

        $steps = array_values(array_filter(self::events($this->chat('Hola')), fn (array $event) => $event[0] === 'step'));

        $this->assertSame([['step', ['type' => 'plan_rejected', 'reason' => 'El plan pide agentes, repositorios o rutas no autorizados.']]], $steps);
    }

    public function test_a_stopped_reply_ends_without_trying_another_key_and_the_next_message_works(): void
    {
        $conversation = Conversation::factory()->for($this->luis->tenant)->for($this->luis)->create();
        // El usuario detiene la respuesta mientras el proveedor todavía no contesta.
        $calls = 0;
        $this->app->bind(AIProviderInterface::class, function () use ($conversation, &$calls) {
            return new class($conversation->id, $calls) extends FakeAIProvider
            {
                public function __construct(private string $id, private int &$calls)
                {
                    parent::__construct();
                }

                public function stream(Message ...$messages): \Generator
                {
                    $this->calls++;
                    TurnStops::request($this->id);
                    throw HttpException::networkError(HttpRequest::post('http://modelo'), 'cortado');
                    yield;
                }
            };
        });
        AiKey::forceCreate(['tenant_id' => $this->luis->tenant_id, 'user_id' => $this->luis->id, 'proveedor' => 'anthropic', 'etiqueta' => 'Respaldo', 'clave' => 'otra-clave-0000000000']);

        $events = self::events($this->chat('Hola', $conversation->id));

        $this->assertSame(['error', ['code' => 'REPLY_STOPPED', 'message' => 'Respuesta detenida.']], end($events));
        $this->assertSame(1, $calls);
        $this->fakeModel(new AssistantMessage('Sigo aquí'));
        $this->assertSame('Sigo aquí', self::text(self::events($this->chat('¿Sigues?', $conversation->id)), 'delta'));
    }

    public function test_only_the_owner_can_stop_a_reply(): void
    {
        $mine = Conversation::factory()->for($this->luis->tenant)->for($this->luis)->create();
        $demo = User::query()->where('email', 'demo@example.com')->firstOrFail();
        $other = Conversation::factory()->for($this->luis->tenant)->for($demo)->create();

        $this->postJson("/api/conversations/{$mine->id}/stop", [], ['X-Tenant' => 'yomar'])->assertNoContent();
        $this->postJson("/api/conversations/{$other->id}/stop", [], ['X-Tenant' => 'yomar'])->assertNotFound();

        $this->assertSame([true, false], [TurnStops::requested($mine->id), TurnStops::requested($other->id)]);
    }

    /** Un servidor que acepta la conexión y nunca responde, como el Gemini que se quedó colgado. */
    public function test_a_silent_model_is_cut_and_a_stop_is_heard_while_waiting(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $url = 'http://'.stream_socket_get_name($server, false);
        $elapsed = function (AiHttpClient $client) use ($url): float {
            $started = microtime(true);
            try {
                $client->stream(HttpRequest::post($url));
                $this->fail('La llamada debía cortarse.');
            } catch (HttpException) {
                return microtime(true) - $started;
            }
        };

        $this->assertEqualsWithDelta(2, $elapsed(new AiHttpClient(2)), 1.8);
        $this->assertLessThan(4, $elapsed(new AiHttpClient(60, fn () => true)));
        fclose($server);
    }

    private function chat(string $message, ?string $conversationId = null): TestResponse
    {
        return $this->postJson('/api/chat', ['message' => $message, 'conversationId' => $conversationId], ['X-Tenant' => 'yomar']);
    }

    /** @param  list<array{string, array<string, mixed>}>  $events */
    private static function text(array $events, string $name): string
    {
        return implode('', array_map(fn (array $event) => $event[0] === $name ? $event[1]['text'] : '', $events));
    }
}
