<?php

namespace Tests\Feature\Agent;

use App\Models\AgentMessage;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use Laravel\Passport\Passport;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ContentBlocks\ReasoningContent;
use NeuronAI\Chat\Messages\ContentBlocks\TextContent;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\Usage;
use Tests\Concerns\InteractsWithTenants;
use Tests\Concerns\ReadsServerEvents;
use Tests\TestCase;

/**
 * Cada conversación es un hilo del agente: su historial queda en `mensajes_agente`, en la base de su
 * empresa. Lo demás del chat (continuar, ocupada, errores, sin clave) lo prueba Api\ChatTest. Una
 * conversación larga se resume antes de responder.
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
}
