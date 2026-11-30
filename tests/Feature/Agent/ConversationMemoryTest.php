<?php

namespace Tests\Feature\Agent;

use App\Models\AgentMessage;
use App\Models\AiKey;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Testing\RequestRecord;
use Tests\TestCase;

/**
 * Cada conversación es un hilo del agente: su historial queda en `mensajes_agente`, dentro de su
 * tenant, y el turno siguiente lo continúa. Una conversación responde un mensaje a la vez.
 */
class ConversationMemoryTest extends TestCase
{
    use RefreshDatabase;
    private Tenant $tenant;
    private User $user;
    private Conversation $conversation;
    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::factory()->create(['slug' => 'yomar']);
        $this->user = User::factory()->for($this->tenant)->create();
        $this->giveAiKey($this->user);
        $this->conversation = Conversation::factory()->for($this->tenant)->for($this->user)->create();
        Passport::actingAs($this->user);
    }
    public function test_the_second_message_continues_the_conversation_of_the_first(): void
    {
        $model = $this->fakeModel(new AssistantMessage('Anotado: te llamas Ana'), new AssistantMessage('Te llamas Ana'));

        $this->send('Me llamo Ana')->assertOk()->assertJsonPath('respuesta', 'Anotado: te llamas Ana');
        $response = $this->send('¿Cómo me llamo?')->assertOk()->assertJsonPath('respuesta', 'Te llamas Ana');

        $this->assertSame(
            [['user', 'Me llamo Ana'], ['assistant', 'Anotado: te llamas Ana'], ['user', '¿Cómo me llamo?'], ['assistant', 'Te llamas Ana']],
            array_map(fn (array $message) => [$message['role'], $message['content']], $response->json('mensajes')),
        );
        // El modelo recibió en el segundo turno lo que se habló en el primero.
        $model->assertSent(fn (RequestRecord $record) => count($record->messages) === 3
            && $record->messages[0]->getContent() === 'Me llamo Ana');
    }
    public function test_the_history_is_saved_in_our_table_inside_the_tenant(): void
    {
        $this->fakeModel(new AssistantMessage('Hola'));

        $this->send('Hola')->assertOk();

        $rows = AgentMessage::withoutTenantScope()->orderBy('id')->get();
        $this->assertSame(['user', 'assistant'], $rows->pluck('role')->all());
        $this->assertSame([$this->conversation->id], $rows->pluck('thread_id')->unique()->values()->all());
        $this->assertSame([$this->tenant->id], $rows->pluck('tenant_id')->unique()->values()->all());
    }
    public function test_the_history_of_another_tenant_is_not_visible(): void
    {
        $this->fakeModel(new AssistantMessage('Hola'));
        $this->send('Hola')->assertOk();

        app(TenantContext::class)->set(Tenant::factory()->create());

        $this->assertSame(0, AgentMessage::where('thread_id', $this->conversation->id)->count());
    }
    public function test_a_message_while_the_conversation_is_answering_another_one_is_rejected(): void
    {
        $model = $this->fakeModel(new AssistantMessage('no debería llegar'));
        $running = Cache::lock("agente.conversacion.{$this->conversation->id}", 60);
        $running->get();

        $this->send('Hola')->assertConflict()->assertJsonPath('message', 'La conversación todavía está respondiendo el mensaje anterior.');

        $model->assertNothingSent();
        $running->release();
    }
    public function test_other_conversations_of_the_same_user_do_not_wait(): void
    {
        $this->fakeModel(new AssistantMessage('Hola desde la otra'));
        $other = Conversation::factory()->for($this->tenant)->for($this->user)->create();
        Cache::lock("agente.conversacion.{$this->conversation->id}", 60)->get();

        $this->postJson("/api/v1/tenants/yomar/conversaciones/{$other->id}/mensajes", ['mensaje' => 'Hola'])
            ->assertOk()
            ->assertJsonPath('respuesta', 'Hola desde la otra');
    }
    public function test_a_failed_turn_is_reported_without_details_and_frees_the_conversation(): void
    {
        // Sin respuestas en la cola, el proveedor falso falla como un proveedor caído.
        $model = $this->fakeModel();

        $this->send('Hola')->assertStatus(502)->assertExactJson(['message' => 'El agente no pudo completar la respuesta.']);

        $model->addResponses(new AssistantMessage('Ahora sí'));
        $this->send('Hola otra vez')->assertOk()->assertJsonPath('respuesta', 'Ahora sí');
    }
    public function test_the_message_is_required(): void
    {
        $this->send('')->assertUnprocessable()->assertJsonValidationErrors('mensaje');
    }
    public function test_a_conversation_of_another_member_does_not_exist_for_you(): void
    {
        $this->fakeModel(new AssistantMessage('no debería llegar'));
        $foreign = Conversation::factory()->for($this->tenant)->for(User::factory()->for($this->tenant)->create())->create();

        $this->postJson("/api/v1/tenants/yomar/conversaciones/{$foreign->id}/mensajes", ['mensaje' => 'Hola'])->assertNotFound();
    }
    public function test_deleting_the_conversation_deletes_its_history(): void
    {
        $this->fakeModel(new AssistantMessage('Hola'));
        $this->send('Hola')->assertOk();

        $this->conversation->delete();

        $this->assertSame(0, AgentMessage::withoutTenantScope()->count());
    }
    public function test_without_an_ai_key_the_user_is_asked_to_configure_it_and_the_model_is_not_called(): void
    {
        $model = $this->fakeModel(new AssistantMessage('Hola'));
        AiKey::withoutTenantScope()->delete();

        $this->send('Hola')->assertUnprocessable()->assertJsonPath('message', 'Configura tu clave de IA antes de usar el agente.');
        $model->assertCallCount(0);

        // La conversación queda libre: con la clave configurada, el siguiente mensaje responde.
        $this->giveAiKey($this->user);
        $this->send('Hola')->assertOk()->assertJsonPath('respuesta', 'Hola');
    }
    private function send(string $message): TestResponse
    {
        return $this->postJson("/api/v1/tenants/yomar/conversaciones/{$this->conversation->id}/mensajes", ['mensaje' => $message]);
    }
}
