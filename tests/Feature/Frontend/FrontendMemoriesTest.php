<?php

namespace Tests\Feature\Frontend;

use App\Models\Memory;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * GET y DELETE /api/me/memories: el frontend ve y borra lo que el agente recuerda del usuario. Solo sus
 * memorias, en el tenant de `X-Tenant`; las de otro usuario o tenant responden 404.
 */
class FrontendMemoriesTest extends TestCase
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
    }

    public function test_the_user_sees_only_their_memories_general_ones_first(): void
    {
        $repo = $this->memoryOf($this->user, 'En web usamos tabs.', 'web');
        $general = $this->memoryOf($this->user, 'Respuestas cortas.');
        $this->memoryOf(User::factory()->for($this->tenant)->create(), 'De otro usuario.');
        Passport::actingAs($this->user);

        $this->getJson('/api/me/memories', ['X-Tenant' => 'yomar'])
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0', [
                'id' => $general->id, 'content' => 'Respuestas cortas.', 'repository' => null, 'source' => 'USER',
                'conversationId' => null, 'planId' => null,
                'createdAt' => $general->created_at->toIso8601String(), 'updatedAt' => $general->updated_at->toIso8601String(),
            ])
            ->assertJsonPath('data.1.id', $repo->id)
            ->assertJsonPath('data.1.repository', 'web');
    }

    public function test_the_user_deletes_their_memory(): void
    {
        $memory = $this->memoryOf($this->user, 'Algo que ya no aplica.');
        Passport::actingAs($this->user);

        $this->deleteJson("/api/me/memories/{$memory->id}", [], ['X-Tenant' => 'yomar'])->assertNoContent();

        $this->assertSame(0, Memory::query()->count());
    }

    public function test_the_memory_of_another_user_or_tenant_does_not_exist(): void
    {
        $other = $this->memoryOf(User::factory()->for($this->tenant)->create(), 'De otro usuario.');
        $tenant = Tenant::factory()->create(['slug' => 'otro']);
        app(TenantContext::class)->set($tenant);
        $foreign = $this->memoryOf(User::factory()->for($tenant)->create(), 'De otro tenant.');
        app(TenantContext::class)->set($this->tenant);
        Passport::actingAs($this->user);

        $this->deleteJson("/api/me/memories/{$other->id}", [], ['X-Tenant' => 'yomar'])->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
        $this->deleteJson("/api/me/memories/{$foreign->id}", [], ['X-Tenant' => 'yomar'])->assertNotFound();
        $this->assertSame(2, Memory::withoutTenantScope()->count());
    }

    public function test_it_requires_a_token(): void
    {
        $this->getJson('/api/me/memories', ['X-Tenant' => 'yomar'])->assertUnauthorized();
    }

    private function memoryOf(User $user, string $content, ?string $repository = null): Memory
    {
        return Memory::forceCreate(['user_id' => $user->id, 'contenido' => $content, 'repositorio' => $repository]);
    }
}
