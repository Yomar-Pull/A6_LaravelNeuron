<?php

namespace Tests\Feature\Frontend;

use App\Models\ExecutionPlan;
use App\Models\Permission;
use App\Models\PlanProposal;
use App\Models\Repository;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Tools\ToolCall;
use Tests\TestCase;

/**
 * Los planes del frontend: el chat avisa con el evento `plan`, la tarjeta lo pide con GET /api/plans/{id}
 * y el usuario lo aprueba o lo rechaza. Aprobar retoma el turno en pausa, que registra el plan y corre
 * sus etapas (la cola de los tests es síncrona: corren dentro de la misma petición).
 *
 * Con los datos del seeder, luis tiene el agente coder y los repos api (por rol) y web (directo).
 */
class FrontendPlansTest extends TestCase
{
    use ReadsServerEvents, RefreshDatabase;
    private Tenant $tenant;
    private User $luis;
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->tenant = Tenant::query()->where('slug', 'yomar')->firstOrFail();
        $this->luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->giveAiKey($this->luis);
        Passport::actingAs($this->luis);
    }
    public function test_a_proposed_plan_waits_for_approval_with_its_tasks(): void
    {
        $this->fakeModel($this->proposes());

        $id = $this->propose();

        $this->getJson("/api/plans/{$id}", ['X-Tenant' => 'yomar'])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending_approval')
            ->assertJsonPath('data.canApprove', true)
            ->assertJsonPath('data.title', 'web-1')
            ->assertJsonPath('data.tasks', [[
                'key' => 'web', 'agent' => 'coder', 'repository' => 'web', 'action' => null, 'area' => null,
                'instructions' => 'Actualiza el formulario', 'integratesWith' => [], 'paths' => ['src/'], 'handoff' => null,
                'status' => 'pending', 'branch' => null, 'pullRequestUrl' => null, 'summary' => null, 'error' => null,
            ]]);
        $this->assertSame(0, ExecutionPlan::withoutTenantScope()->count());
    }
    public function test_approving_runs_the_plan_and_frees_the_conversation(): void
    {
        $model = $this->fakeModel(
            $this->proposes(),
            new AssistantMessage('Formulario actualizado.'),
            new AssistantMessage('Listo, el plan quedó registrado.'),
        );
        $id = $this->propose();

        $this->approve($id)
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.canApprove', false)
            ->assertJsonPath('data.tasks.0.status', 'completed')
            ->assertJsonPath('data.tasks.0.summary', 'Formulario actualizado.');

        $this->assertSame('completado', ExecutionPlan::withoutTenantScope()->sole()->estado->value);
        $this->assertNotNull(PlanProposal::withoutTenantScope()->sole()->decidido_en);
        // La conversación ya no espera: acepta el mensaje siguiente.
        $model->addResponses(new AssistantMessage('¿Algo más?'));
        $conversation = PlanProposal::withoutTenantScope()->sole()->conversacion_id;
        $events = self::events($this->postJson('/api/chat', ['message' => 'Gracias', 'conversationId' => $conversation], ['X-Tenant' => 'yomar']));
        $this->assertSame('done', end($events)[0]);
    }
    public function test_rejecting_keeps_the_reason_and_runs_nothing(): void
    {
        $model = $this->fakeModel($this->proposes(), new AssistantMessage('Entendido, propongo otro plan.'));
        $id = $this->propose();

        $this->postJson("/api/plans/{$id}/reject", ['reason' => 'Solo el formulario de contacto'], ['X-Tenant' => 'yomar'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejectionReason', 'Solo el formulario de contacto');

        $this->assertSame(0, ExecutionPlan::withoutTenantScope()->count());
        $this->assertStringContainsString('Solo el formulario de contacto', $this->toolResultSentTo($model));
    }
    public function test_a_plan_already_decided_cannot_be_decided_again(): void
    {
        $this->fakeModel($this->proposes(), new AssistantMessage('Entendido.'));
        $id = $this->propose();
        $this->postJson("/api/plans/{$id}/reject", [], ['X-Tenant' => 'yomar'])->assertOk();

        $this->approve($id)
            ->assertConflict()
            ->assertExactJson(['error' => ['code' => 'PLAN_NOT_PENDING', 'message' => 'Este plan ya no está pendiente de aprobación.']]);
        $this->postJson("/api/plans/{$id}/reject", [], ['X-Tenant' => 'yomar'])->assertConflict();
    }
    public function test_a_permission_revoked_while_waiting_blocks_the_approval(): void
    {
        $model = $this->fakeModel($this->proposes());
        $id = $this->propose();
        app(TenantContext::class)->set($this->tenant);
        Permission::query()->where('user_id', $this->luis->id)
            ->where('repositorio_id', Repository::query()->where('slug', 'web')->value('id'))
            ->delete();

        $this->getJson("/api/plans/{$id}", ['X-Tenant' => 'yomar'])->assertJsonPath('data.canApprove', false);
        $this->approve($id)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'PLAN_NOT_APPROVABLE')
            ->assertJsonPath('error.details.code', 'PERMISOS_PLAN_RECHAZADOS')
            ->assertJsonPath('error.details.etapas.0.motivos.0.codigo', 'DESTINO_NO_AUTORIZADO');

        // Sigue pendiente y el turno no se retomó.
        $this->getJson("/api/plans/{$id}", ['X-Tenant' => 'yomar'])->assertJsonPath('data.status', 'pending_approval');
        $model->assertCallCount(1);
    }
    public function test_a_decision_through_api_v1_is_seen_by_the_frontend(): void
    {
        $this->fakeModel($this->proposes(), new AssistantMessage('Entendido.'));
        $id = $this->propose();
        $conversation = PlanProposal::withoutTenantScope()->findOrFail($id)->conversacion_id;

        $this->postJson("/api/v1/tenants/yomar/conversaciones/{$conversation}/aprobaciones", ['decisiones' => [['id' => 'call-1', 'decision' => 'rechazar', 'motivo' => 'No']]])
            ->assertOk()
            ->assertJsonPath('aprobacionesPendientes', []);

        $this->getJson("/api/plans/{$id}", ['X-Tenant' => 'yomar'])->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.rejectionReason', 'No');
    }
    public function test_the_conversation_lists_its_plans_most_recent_first(): void
    {
        $this->fakeModel($this->proposes(), new AssistantMessage('Entendido.'), $this->proposes('web-2', 'call-2'));
        $first = $this->propose();
        $conversation = PlanProposal::withoutTenantScope()->findOrFail($first)->conversacion_id;
        $this->postJson("/api/plans/{$first}/reject", [], ['X-Tenant' => 'yomar'])->assertOk();
        $second = $this->propose($conversation);

        $this->getJson("/api/conversations/{$conversation}/plans", ['X-Tenant' => 'yomar'])
            ->assertOk()
            ->assertJsonPath('data.*.id', [$second, $first])
            ->assertJsonPath('data.*.status', ['pending_approval', 'rejected']);
    }
    /** A6 todavía no registra la actividad de los agentes (T11): la tarjeta recibe una lista vacía. */
    public function test_the_plan_has_no_recorded_activity_yet(): void
    {
        $this->fakeModel($this->proposes());
        $id = $this->propose();

        $this->getJson("/api/plans/{$id}/events?after=0", ['X-Tenant' => 'yomar'])
            ->assertOk()
            ->assertExactJson(['data' => []]);
    }
    public function test_the_plan_of_another_member_does_not_exist(): void
    {
        $this->fakeModel($this->proposes());
        $id = $this->propose();
        Passport::actingAs(User::query()->where('email', 'demo@example.com')->firstOrFail());

        $this->getJson("/api/plans/{$id}", ['X-Tenant' => 'yomar'])->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
        $this->getJson("/api/plans/{$id}/events", ['X-Tenant' => 'yomar'])->assertNotFound();
        $this->approve($id)->assertNotFound();
        $this->assertSame('pendiente', PlanProposal::withoutTenantScope()->sole()->estado->value);
    }
    /** Pide un cambio por el chat y devuelve el id del evento `plan`. */
    private function propose(?string $conversationId = null): int
    {
        $events = self::events($this->postJson('/api/chat', ['message' => 'Actualiza la web', 'conversationId' => $conversationId], ['X-Tenant' => 'yomar']));
        $plans = array_values(array_filter($events, fn (array $event) => $event[0] === 'plan'));
        $this->assertCount(1, $plans);

        return $plans[0][1]['id'];
    }
    private function approve(int $id): TestResponse
    {
        return $this->postJson("/api/plans/{$id}/approve", [], ['X-Tenant' => 'yomar']);
    }
    private function proposes(string $pipelineId = 'web-1', string $callId = 'call-1'): ToolCallMessage
    {
        return new ToolCallMessage(null, [new ToolCall('registrar_plan', $callId, ['pipelineId' => $pipelineId, 'stages' => [
            ['id' => 'web', 'prompt' => 'Actualiza el formulario', 'agent' => 'coder', 'repository' => 'web', 'dependsOn' => [], 'paths' => ['src/']],
        ]])]);
    }
    /** El resultado de la herramienta que el modelo recibió en su última llamada. */
    private function toolResultSentTo(FakeAIProvider $model): string
    {
        $messages = $model->getRecorded()[array_key_last($model->getRecorded())]->messages;
        $results = array_values(array_filter($messages, fn ($message) => $message instanceof ToolResultMessage));

        return (string) end($results)->getToolCalls()[0]->getResult();
    }
}
