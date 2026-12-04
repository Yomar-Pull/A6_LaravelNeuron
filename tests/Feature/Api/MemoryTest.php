<?php

namespace Tests\Feature\Api;

use App\Models\Memory;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Collection;
use Laravel\Passport\Passport;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * GET y DELETE /api/me/memories: el frontend ve y borra lo que el agente recuerda del usuario. Solo sus
 * memorias, en el tenant de `X-Tenant`; las de otro usuario o tenant responden 404.
 */
class MemoryTest extends TestCase
{
    use InteractsWithTenants;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enterTenant($this->createTenant('yomar'));
        $this->user = User::factory()->create();
    }

    public function test_the_user_sees_only_their_memories_general_ones_first(): void
    {
        $repo = Memory::factory()->for($this->user)->create(['contenido' => 'En web usamos tabs.', 'repositorio' => 'web']);
        $general = Memory::factory()->for($this->user)->create(['contenido' => 'Respuestas cortas.']);
        Memory::factory()->create(['contenido' => 'De otro usuario.']);
        Passport::actingAs($this->user);

        $this->getJson('/api/me/memories')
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
        $memory = Memory::factory()->for($this->user)->create(['contenido' => 'Algo que ya no aplica.']);
        Passport::actingAs($this->user);

        $this->deleteJson("/api/me/memories/{$memory->id}")->assertNoContent();

        $this->assertSame(0, Memory::query()->count());
    }

    public function test_the_memory_of_another_user_or_tenant_does_not_exist(): void
    {
        $other = Memory::factory()->create(['contenido' => 'De otro usuario.']);
        // Tres, para que el id de la última no exista en esta empresa.
        $tenant = $this->createTenant('otro');
        $foreign = $tenant->run(fn () => Collection::times(3, fn () => Memory::factory()->create(['contenido' => 'De otro tenant.']))->last());
        Passport::actingAs($this->user);

        $this->deleteJson("/api/me/memories/{$other->id}")->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
        $this->deleteJson("/api/me/memories/{$foreign->id}")->assertNotFound();
        $this->assertModelExists($other);
        $this->assertSame(3, $tenant->run(fn () => Memory::query()->count()));
    }

    public function test_it_requires_a_token(): void
    {
        $this->getJson('/api/me/memories')->assertUnauthorized();
    }

}
