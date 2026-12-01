<?php

namespace Tests\Feature\Frontend;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * La memoria del frontend (contrato de A5). A6 todavía no guarda memorias: la lista va vacía y ninguna
 * se puede borrar, sin que la sección de Ajustes muestre un error.
 */
class FrontendMemoriesTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void
    {
        parent::setUp();
        Passport::actingAs(User::factory()->for(Tenant::factory()->create(['slug' => 'yomar']))->create());
    }
    public function test_the_list_is_empty_because_a6_keeps_no_memories_yet(): void
    {
        $this->getJson('/api/me/memories', ['X-Tenant' => 'yomar'])
            ->assertOk()
            ->assertExactJson(['data' => []]);
    }
    public function test_deleting_a_memory_is_not_found_because_none_exists_404(): void
    {
        $this->deleteJson('/api/me/memories/1', [], ['X-Tenant' => 'yomar'])
            ->assertNotFound()
            ->assertJsonPath('error.code', 'NOT_FOUND');
    }
}
