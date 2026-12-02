<?php

namespace Tests\Feature\Agent;

use App\Models\AgentMessage;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use Laravel\Passport\Passport;
use NeuronAI\Chat\Messages\AssistantMessage;
use Tests\Concerns\InteractsWithTenants;
use Tests\Concerns\ReadsServerEvents;
use Tests\TestCase;

/**
 * Cada conversación es un hilo del agente: su historial queda en `mensajes_agente`, en la base de su
 * empresa. Lo demás del chat (continuar, ocupada, errores, sin clave) lo prueba Api\ChatTest.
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
}
