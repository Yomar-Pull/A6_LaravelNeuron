<?php

namespace Tests\Feature\Api;

use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * T03: cada conversación queda ligada al usuario y al tenant de la ruta, y las conversaciones
 * ajenas se rechazan como si no existieran.
 */
class ConversationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::factory()->create(['slug' => 'yomar']);
        $this->user = User::factory()->for($this->tenant)->create();
    }

    public function test_a_new_conversation_belongs_to_the_user_and_the_tenant_of_the_route(): void
    {
        Passport::actingAs($this->user);

        $id = $this->postJson('/api/v1/tenants/yomar/conversaciones', ['titulo' => 'Salud del API'])
            ->assertCreated()
            ->assertJsonPath('data.titulo', 'Salud del API')
            ->assertJsonStructure(['data' => ['id', 'titulo', 'creadoEn', 'actualizadoEn']])
            ->json('data.id');

        $conversation = Conversation::withoutTenantScope()->findOrFail($id);
        $this->assertSame($this->user->id, $conversation->user_id);
        $this->assertSame($this->tenant->id, $conversation->tenant_id);
    }

    public function test_the_owner_and_tenant_cannot_be_chosen_by_the_client(): void
    {
        $other = Tenant::factory()->create();
        Passport::actingAs($this->user);

        $id = $this->postJson('/api/v1/tenants/yomar/conversaciones', ['user_id' => 999, 'tenant_id' => $other->id])
            ->assertCreated()
            ->json('data.id');

        $conversation = Conversation::withoutTenantScope()->findOrFail($id);
        $this->assertSame($this->user->id, $conversation->user_id);
        $this->assertSame($this->tenant->id, $conversation->tenant_id);
    }

    public function test_the_list_only_shows_the_users_own_conversations(): void
    {
        $own = $this->conversationOf($this->user, $this->tenant);
        $this->conversationOf(User::factory()->for($this->tenant)->create(), $this->tenant);
        $otro = Tenant::factory()->create();
        $this->conversationOf(User::factory()->for($otro)->create(), $otro);
        Passport::actingAs($this->user);

        $this->getJson('/api/v1/tenants/yomar/conversaciones')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $own->id);
    }

    public function test_the_owner_opens_their_conversation(): void
    {
        $conversation = $this->conversationOf($this->user, $this->tenant);
        Passport::actingAs($this->user);

        $this->getJson("/api/v1/tenants/yomar/conversaciones/{$conversation->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $conversation->id);
    }

    public function test_a_conversation_of_another_member_of_the_tenant_does_not_exist_for_you(): void
    {
        $conversation = $this->conversationOf(User::factory()->for($this->tenant)->create(), $this->tenant);
        Passport::actingAs($this->user);

        $this->assertForeign('yomar', $conversation);
    }

    public function test_a_conversation_of_another_tenant_cannot_be_reached(): void
    {
        $otro = Tenant::factory()->create(['slug' => 'otro']);
        $conversation = $this->conversationOf(User::factory()->for($otro)->create(), $otro);
        Passport::actingAs($this->user);

        // Ni por mi tenant (no está ahí) ni por el suyo (no es mi tenant).
        $this->assertForeign('yomar', $conversation);
        $this->getJson("/api/v1/tenants/otro/conversaciones/{$conversation->id}")->assertNotFound();
    }

    public function test_an_unknown_conversation_looks_the_same_as_a_foreign_one(): void
    {
        Passport::actingAs($this->user);

        $this->getJson('/api/v1/tenants/yomar/conversaciones/01JNOEXISTE0000000000000000')->assertNotFound();
    }

    private function conversationOf(User $user, Tenant $tenant): Conversation
    {
        return Conversation::factory()->for($tenant)->for($user)->create();
    }

    private function assertForeign(string $tenant, Conversation $conversation): void
    {
        $this->getJson("/api/v1/tenants/{$tenant}/conversaciones/{$conversation->id}")->assertNotFound();
        $this->getJson("/api/v1/tenants/{$tenant}/conversaciones")->assertJsonMissing(['id' => $conversation->id]);
    }
}
