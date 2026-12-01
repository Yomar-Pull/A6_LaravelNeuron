<?php

namespace Tests\Feature\Frontend;

use App\Models\AgentMessage;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use NeuronAI\Chat\History\EloquentMessageStore;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Tools\ToolCall;
use Tests\TestCase;

/**
 * El historial del frontend: solo las conversaciones propias del tenant de `X-Tenant`, sus mensajes
 * visibles y el borrado. Las de otro miembro u otro tenant responden 404, como si no existieran.
 */
class FrontendConversationsTest extends TestCase
{
    use RefreshDatabase;
    private Tenant $tenant;
    private User $user;
    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::factory()->create(['slug' => 'yomar']);
        $this->user = User::factory()->for($this->tenant)->create();
        app(TenantContext::class)->set($this->tenant);
        Passport::actingAs($this->user);
    }
    public function test_the_list_shows_only_the_users_conversations_most_recent_first(): void
    {
        $old = $this->conversationOf($this->user, ['titulo' => 'Vieja', 'updated_at' => now()->subDay()]);
        $new = $this->conversationOf($this->user, ['titulo' => 'Nueva']);
        $this->conversationOf(User::factory()->for($this->tenant)->create());

        $this->getJson('/api/conversations?pageSize=1', ['X-Tenant' => 'yomar'])
            ->assertOk()
            ->assertJsonPath('data', [['id' => $new->id, 'title' => 'Nueva', 'createdAt' => $new->created_at->toIso8601String(), 'updatedAt' => $new->updated_at->toIso8601String()]])
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.last_page', 2);
        $this->getJson('/api/conversations?page=2&pageSize=1', ['X-Tenant' => 'yomar'])->assertJsonPath('data.0.id', $old->id);
    }
    public function test_the_messages_show_what_the_user_and_the_agent_wrote_without_tool_calls(): void
    {
        $conversation = $this->conversationOf($this->user);
        $store = new EloquentMessageStore(AgentMessage::class);
        $store->append($conversation->id, new UserMessage('Actualiza la web'));
        $store->append($conversation->id, new ToolCallMessage(null, [new ToolCall('registrar_plan', 'call-1', ['pipelineId' => 'web-1'])]));
        $store->append($conversation->id, new AssistantMessage('Listo, el plan quedó registrado.'));

        $response = $this->getJson("/api/conversations/{$conversation->id}/messages", ['X-Tenant' => 'yomar'])->assertOk();

        $this->assertSame(
            [['user', 'Actualiza la web', 'COMPLETED'], ['assistant', 'Listo, el plan quedó registrado.', 'COMPLETED']],
            array_map(fn (array $message) => [$message['role'], $message['content'], $message['status']], $response->json('data')),
        );
        $this->assertNotNull($response->json('data.0.createdAt'));
    }
    public function test_a_conversation_of_another_member_or_tenant_does_not_exist(): void
    {
        $ofAnotherMember = $this->conversationOf(User::factory()->for($this->tenant)->create());
        $otherTenant = Tenant::factory()->create();
        app(TenantContext::class)->set($otherTenant);
        $ofAnotherTenant = $this->conversationOf(User::factory()->for($otherTenant)->create());

        foreach ([$ofAnotherMember, $ofAnotherTenant] as $conversation) {
            $this->getJson("/api/conversations/{$conversation->id}/messages", ['X-Tenant' => 'yomar'])
                ->assertNotFound()
                ->assertExactJson(['error' => ['code' => 'NOT_FOUND', 'message' => 'El recurso no existe.']]);
            $this->deleteJson("/api/conversations/{$conversation->id}", [], ['X-Tenant' => 'yomar'])->assertNotFound();
        }
        $this->assertSame(2, Conversation::withoutTenantScope()->count());
    }
    public function test_deleting_a_conversation_removes_it_and_its_history(): void
    {
        $conversation = $this->conversationOf($this->user);
        (new EloquentMessageStore(AgentMessage::class))->append($conversation->id, new UserMessage('Hola'));

        $this->deleteJson("/api/conversations/{$conversation->id}", [], ['X-Tenant' => 'yomar'])->assertNoContent();

        $this->assertModelMissing($conversation);
        $this->assertSame(0, AgentMessage::withoutTenantScope()->count());
        $this->getJson("/api/conversations/{$conversation->id}/messages", ['X-Tenant' => 'yomar'])->assertNotFound();
    }
    /** @param  array<string, mixed>  $attributes */
    private function conversationOf(User $user, array $attributes = []): Conversation
    {
        return Conversation::factory()->for($user->tenant)->for($user)->create($attributes);
    }
}
