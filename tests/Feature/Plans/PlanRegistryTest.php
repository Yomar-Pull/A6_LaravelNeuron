<?php

namespace Tests\Feature\Plans;

use App\Models\Conversation;
use App\Models\ExecutionPlan;
use App\Models\Tenant;
use App\Services\Agent\RunContext;
use App\Services\Plans\PlanRegistry;
use App\Services\Plans\PlanRejected;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * T04: un plan aprobado se guarda una vez por `pipelineId` en cada conversación. Repetirlo devuelve el
 * mismo registro; usar el nombre para otro plan se rechaza; otra conversación no choca.
 */
class PlanRegistryTest extends TestCase
{
    use RefreshDatabase;

    private const VALIDATION = ['aprobado' => true, 'etapas' => []];

    private PlanRegistry $registry;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        $tenant = Tenant::factory()->create();
        app(TenantContext::class)->set($tenant);
        $this->conversation = Conversation::factory()->for($tenant)->create();
        $this->registry = new PlanRegistry;
    }

    public function test_an_approved_plan_is_stored_with_its_fingerprint(): void
    {
        $record = $this->registry->register($this->plan(), self::VALIDATION, RunContext::for($this->conversation));

        $this->assertSame('plan-1', $record->pipeline_id);
        $this->assertSame(PlanRegistry::fingerprint($this->plan()), $record->huella);
        $this->assertSame($this->plan(), $record->fresh()->plan);
        $this->assertSame($this->conversation->tenant_id, $record->tenant_id);
    }

    public function test_repeating_the_same_plan_returns_the_existing_record_even_with_other_key_order(): void
    {
        $context = RunContext::for($this->conversation);
        $first = $this->registry->register($this->plan(), self::VALIDATION, $context);

        $reordered = array_reverse($this->plan(), true);
        $reordered['stages'][0] = array_reverse($reordered['stages'][0], true);
        $again = $this->registry->register($reordered, self::VALIDATION, $context);

        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, ExecutionPlan::query()->count());
    }

    public function test_the_same_pipeline_id_for_another_plan_is_rejected(): void
    {
        $context = RunContext::for($this->conversation);
        $this->registry->register($this->plan(), self::VALIDATION, $context);

        $other = $this->plan();
        $other['stages'][0]['paths'] = ['docs/'];

        try {
            $this->registry->register($other, self::VALIDATION, $context);
            $this->fail('Se esperaba PLAN_CONFLICTIVO.');
        } catch (PlanRejected $rejection) {
            $this->assertSame('PLAN_CONFLICTIVO', $rejection->errorCode);
        }
    }

    public function test_the_same_pipeline_id_in_another_conversation_does_not_collide(): void
    {
        $other = Conversation::factory()->for($this->conversation->tenant)->create();
        $changed = $this->plan();
        $changed['stages'][0]['paths'] = ['docs/'];

        $this->registry->register($this->plan(), self::VALIDATION, RunContext::for($this->conversation));
        $this->registry->register($changed, self::VALIDATION, RunContext::for($other));

        $this->assertSame(2, ExecutionPlan::query()->count());
    }

    /** @return array<string, mixed> */
    private function plan(): array
    {
        return ['pipelineId' => 'plan-1', 'stages' => [
            ['id' => 'api', 'prompt' => 'Agregar el endpoint de salud', 'agent' => 'coder', 'repository' => 'api', 'dependsOn' => [], 'paths' => ['src/']],
        ]];
    }
}
