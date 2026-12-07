<?php

namespace Tests\Feature\Agent;

use App\Models\AgentMessage;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use Generator;
use Laravel\Passport\Passport;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ContentBlocks\ReasoningContent;
use NeuronAI\Chat\Messages\ContentBlocks\TextContent;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\Usage;
use NeuronAI\Exceptions\ProviderException;
use NeuronAI\Providers\ProviderResponse;
use NeuronAI\Testing\FakeAIProvider;
use Tests\Concerns\InteractsWithTenants;
use Tests\Concerns\ReadsServerEvents;
use Tests\TestCase;

/**
 * Cada conversación es un hilo del agente: su historial queda en `mensajes_agente`, en la base de su
 * empresa. Lo demás del chat (continuar, ocupada, errores, sin clave) lo prueba Api\ChatTest. Una
 * conversación larga se resume antes de responder, y un error al resumir o al responder no pierde nada.
 */
class ConversationMemoryTest extends TestCase
{
    use InteractsWithTenants, ReadsServerEvents;

    private Tenant $tenant;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->enterTenant($this->createTenant('yomar'));
        $user = User::factory()->create();
        $this->giveAiKey($user);
        $this->conversation = Conversation::factory()->for($user)->create();
        Passport::actingAs($user);
    }

    public function test_both_sides_of_every_turn_are_saved_in_order_in_the_thread_of_the_conversation(): void
    {
        $this->fakeModel(new AssistantMessage('Anotado: te llamas Ana'), new AssistantMessage('Te llamas Ana'));

        $this->chat($this->conversation, 'Me llamo Ana');
        $this->chat($this->conversation, '¿Cómo me llamo?');

        $this->assertSame(['user', 'assistant', 'user', 'assistant'], AgentMessage::query()->orderBy('id')->pluck('role')->all());
        $this->assertSame([$this->conversation->id], AgentMessage::query()->distinct()->pluck('thread_id')->all());
        $this->assertSame(
            ['Me llamo Ana', 'Anotado: te llamas Ana', '¿Cómo me llamo?', 'Te llamas Ana'],
            $this->getJson("/api/conversations/{$this->conversation->id}/messages")->json('data.*.content'),
        );
    }

    public function test_the_model_receives_what_was_said_before_in_the_same_conversation_and_not_in_another(): void
    {
        $model = $this->fakeModel(new AssistantMessage('Anotado: te llamas Ana'), new AssistantMessage('Te llamas Ana'), new AssistantMessage('No lo sé'));
        $other = Conversation::factory()->for($this->conversation->user)->create();

        $this->chat($this->conversation, 'Me llamo Ana');
        $this->chat($this->conversation, '¿Cómo me llamo?');
        $this->chat($other, '¿Cómo me llamo?');

        $sent = fn (int $request) => array_map(fn (Message $message) => $message->getContent(), $model->getRecorded()[$request]->messages);
        $this->assertSame(['Me llamo Ana', 'Anotado: te llamas Ana', '¿Cómo me llamo?'], $sent(1));
        $this->assertSame(['¿Cómo me llamo?'], $sent(2));
    }

    public function test_the_history_stays_in_the_database_of_its_tenant(): void
    {
        $this->fakeModel(new AssistantMessage('Hola'));

        $this->chat($this->conversation, 'Hola');

        $this->assertSame(2, AgentMessage::query()->count());
        $this->assertSame(0, $this->createTenant('otro')->run(fn () => AgentMessage::query()->count()));
    }

    public function test_a_long_conversation_is_summarized_before_the_answer_and_the_chat_starts_with_the_summary(): void
    {
        $model = $this->fakeModel(
            new AssistantMessage('Anotado A'),
            new AssistantMessage('Anotado B'),
            // El proveedor midió 60 000 tokens: el historial pasa los 50 000 de NeuronAI.
            (new AssistantMessage('Anotado C'))->setUsage(new Usage(60000, 100)),
            new AssistantMessage('Pediste A, B y C.'),
            new AssistantMessage('Anotado D'),
        );

        $this->chat($this->conversation, 'Haz A');
        $this->chat($this->conversation, 'Haz B');
        $this->chat($this->conversation, 'Haz C');
        $this->chat($this->conversation, 'Haz D');

        [, , , $summary, $answer] = $model->getRecorded();
        $this->assertSame('chat', $summary->method);
        $this->assertStringContainsString('Resume la parte anterior de esta conversación', $summary->messages[0]->getContent());
        $this->assertStringContainsString('Haz A', $summary->messages[0]->getContent());
        $this->assertStringNotContainsString('Haz A', json_encode(array_map(fn ($message) => $message->getContent(), $answer->messages)));
        $this->assertSame(
            [
                ['summary', 'Pediste A, B y C.'],
                ['assistant', 'Anotado A'],
                ['user', 'Haz B'],
                ['assistant', 'Anotado B'],
                ['user', 'Haz C'],
                ['assistant', 'Anotado C'],
                ['user', 'Haz D'],
                ['assistant', 'Anotado D'],
            ],
            array_map(
                fn (array $message) => [$message['role'], $message['content']],
                $this->getJson("/api/conversations/{$this->conversation->id}/messages")->json('data'),
            ),
        );
    }

    /**
     * Claude firma cada bloque de pensamiento contra lo que había antes. El resumen cambia ese principio:
     * si los mensajes conservados llevaran su pensamiento, Claude rechazaría el pedido siguiente.
     */
    public function test_the_messages_kept_after_a_summary_lose_the_reasoning_of_the_model_and_keep_their_text(): void
    {
        $thinking = fn (string $text): AssistantMessage => new AssistantMessage([new ReasoningContent('Pienso.', 'firma'), new TextContent($text)]);
        $model = $this->fakeModel(
            $thinking('Anotado A'),
            $thinking('Anotado B'),
            $thinking('Anotado C')->setUsage(new Usage(60000, 100)),
            new AssistantMessage('Pediste A, B y C.'),
            new AssistantMessage('Anotado D'),
        );

        $this->chat($this->conversation, 'Haz A');
        $this->chat($this->conversation, 'Haz B');
        $this->chat($this->conversation, 'Haz C');
        $this->chat($this->conversation, 'Haz D');

        $answer = $model->getRecorded()[4];
        $blocks = array_merge(...array_map(fn (Message $message) => $message->getContentBlocks(), $answer->messages));
        $this->assertSame([], array_filter($blocks, fn ($block) => $block instanceof ReasoningContent));
        $this->assertSame(
            ['Anotado A', 'Haz B', 'Anotado B', 'Haz C', 'Anotado C', 'Haz D'],
            array_slice(array_map(fn (Message $message) => $message->getContent(), $answer->messages), 1),
        );
        $this->assertSame(0, AgentMessage::query()->where('content', 'like', '%"reasoning"%')->count());
    }

    /** Resumir solo ahorra tokens: si el modelo falla al resumir, NeuronAI deja el historial como estaba. */
    public function test_if_the_summary_fails_the_answer_arrives_and_no_message_is_lost(): void
    {
        $model = $this->failsOnce('chat',
            new AssistantMessage('Anotado A'),
            new AssistantMessage('Anotado B'),
            (new AssistantMessage('Anotado C'))->setUsage(new Usage(60000, 100)),
            (new AssistantMessage('Anotado D'))->setUsage(new Usage(60000, 100)),
            new AssistantMessage('Pediste A, B, C y D.'),
            new AssistantMessage('Anotado E'),
        );

        foreach (['Haz A', 'Haz B', 'Haz C', 'Haz D'] as $message) {
            $this->chat($this->conversation, $message);
        }

        $this->assertSame(
            ['Haz A', 'Anotado A', 'Haz B', 'Anotado B', 'Haz C', 'Anotado C', 'Haz D', 'Anotado D'],
            array_column($this->messages(), 'content'),
        );

        // El turno siguiente vuelve a intentarlo, y esta vez resume.
        $this->chat($this->conversation, 'Haz E');

        $this->assertSame(['summary', 'Pediste A, B, C y D.'], [$this->messages()[0]['role'], $this->messages()[0]['content']]);
        $this->assertSame('Anotado E', array_column($this->messages(), 'content')[array_key_last($this->messages())]);
        // El resumen que falló no llega a registrarse: solo queda el que salió bien.
        $this->assertCount(1, array_filter($model->getRecorded(), fn ($request) => $request->method === 'chat'));
    }

    public function test_an_answer_cut_after_the_summary_continues_without_summarizing_or_repeating_again(): void
    {
        // Como el modelo real: cada respuesta mide lo que había antes, así NeuronAI descuenta lo resumido.
        $model = $this->failsOnce('stream',
            (new AssistantMessage('Anotado A'))->setUsage(new Usage(20000, 100)),
            (new AssistantMessage('Anotado B'))->setUsage(new Usage(40000, 100)),
            (new AssistantMessage('Anotado C'))->setUsage(new Usage(60000, 100)),
            new AssistantMessage('Pediste A, B y C.'),
            new AssistantMessage('Anotado D'),
        );
        foreach (['Haz A', 'Haz B', 'Haz C'] as $message) {
            $this->chat($this->conversation, $message);
        }

        // Se resume y, al responder, el modelo falla: la respuesta queda cortada.
        $model->failNext();
        $cut = self::events($this->postJson('/api/chat', ['message' => 'Haz D', 'conversationId' => $this->conversation->id])->assertOk());
        $this->assertSame('error', end($cut)[0]);

        $resumed = self::events($this->postJson("/api/conversations/{$this->conversation->id}/resume")->assertOk());

        $this->assertSame('Anotado D', self::answer($resumed));
        $this->assertSame(
            [['summary', 'Pediste A, B y C.'], ['assistant', 'Anotado A'], ['user', 'Haz B'], ['assistant', 'Anotado B'], ['user', 'Haz C'], ['assistant', 'Anotado C'], ['user', 'Haz D'], ['assistant', 'Anotado D']],
            array_map(fn (array $message) => [$message['role'], $message['content']], $this->messages()),
        );
        $this->assertCount(1, array_filter($model->getRecorded(), fn ($request) => $request->method === 'chat'));
    }

    /** @return list<array<string, mixed>> lo que el chat muestra de la conversación */
    private function messages(): array
    {
        return $this->getJson("/api/conversations/{$this->conversation->id}/messages")->json('data');
    }

    /**
     * Un modelo falso que falla una vez en `chat` (el resumen) o en `stream` (la respuesta). En `chat` falla
     * a la primera; en `stream`, cuando el test llama a failNext().
     */
    private function failsOnce(string $method, Message ...$responses): FakeAIProvider
    {
        $model = new class($method, ...$responses) extends FakeAIProvider
        {
            private bool $failing;

            public function __construct(private readonly string $failingMethod, Message ...$responses)
            {
                parent::__construct(...$responses);
                $this->failing = $failingMethod === 'chat';
            }

            public function failNext(): void
            {
                $this->failing = true;
            }

            public function chat(Message ...$messages): ProviderResponse
            {
                $this->failIfAsked('chat');

                return parent::chat(...$messages);
            }

            public function stream(Message ...$messages): Generator
            {
                $this->failIfAsked('stream');

                return yield from parent::stream(...$messages);
            }

            private function failIfAsked(string $method): void
            {
                if ($this->failing && $method === $this->failingMethod) {
                    $this->failing = false;

                    throw new ProviderException('El proveedor no respondió.');
                }
            }
        };
        $this->fakeProviders(fn () => $model);

        return $model;
    }
}
