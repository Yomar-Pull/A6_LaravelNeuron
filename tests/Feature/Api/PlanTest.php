<?php

namespace Tests\Feature\Api;

use App\Enums\PlanProposalStatus;
use App\Enums\StageStatus;
use App\Models\Conversation;
use App\Models\ExecutionPlan;
use App\Models\Permission;
use App\Models\PlanProposal;
use App\Models\Repository;
use App\Models\User;
use App\Plans\PlanRegistry;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Tools\ToolCall;
use Tests\Concerns\InteractsWithTenants;
use Tests\Concerns\ReadsServerEvents;
use Tests\TestCase;

/**
 * Los planes del frontend: el chat avisa con el evento `plan`, la tarjeta lo pide con GET /api/plans/{id}
 * y el usuario lo aprueba o lo rechaza. Aprobar retoma el turno en pausa, que registra el plan y corre
 * sus etapas (la cola de los tests es síncrona: corren dentro de la misma petición).
 *
 * Con los datos del seeder, luis tiene el agente coder y los repos api (por rol) y web (directo).
 */
class PlanTest extends TestCase
{
    use InteractsWithTenants, ReadsServerEvents;
    private User $luis;
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndEnterYomar();
        $this->luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->giveAiKey($this->luis);
        Passport::actingAs($this->luis);
    }
    public function test_a_proposed_plan_waits_for_approval_with_its_tasks(): void
    {
        $this->fakeModel($this->proposes());

        $id = $this->propose();

        $this->getJson("/api/plans/{$id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'pending_approval')
            ->assertJsonPath('data.canApprove', true)
            ->assertJsonPath('data.title', 'web-1')
            ->assertJsonPath('data.tasks', [[
                'key' => 'web', 'agent' => 'coder', 'repository' => 'web', 'action' => 'repository.write', 'area' => null,
                'instructions' => 'Actualiza el formulario', 'integratesWith' => [], 'paths' => ['src/'], 'handoff' => null,
                'status' => 'pending', 'phase' => null, 'attempts' => 0, 'maxAttempts' => 3, 'nextRetryAt' => null, 'branch' => null, 'pullRequestUrl' => null, 'summary' => null, 'error' => null,
            ]]);
        $this->assertSame(0, ExecutionPlan::query()->count());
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

        $this->assertSame('completado', ExecutionPlan::query()->sole()->estado->value);
        $this->assertNotNull(PlanProposal::query()->sole()->decidido_en);
        // La conversación ya no espera: acepta el mensaje siguiente.
        $model->addResponses(new AssistantMessage('¿Algo más?'));
        $conversation = PlanProposal::query()->sole()->conversacion_id;
        $events = self::events($this->postJson('/api/chat', ['message' => 'Gracias', 'conversationId' => $conversation]));
        $this->assertSame('done', end($events)[0]);
    }
    public function test_the_approval_keeps_the_time_the_owner_approved_and_not_when_the_turn_ended(): void
    {
        $this->fakeModel($this->proposes(), new AssistantMessage('Formulario actualizado.'), new AssistantMessage('Listo.'));
        $id = $this->propose();
        $this->travelTo('2026-12-07 10:00:00');
        // El turno que sigue a la aprobación registra el plan y corre su etapa: para entonces ya es más tarde.
        ExecutionPlan::created(fn () => $this->travelTo('2026-12-07 10:05:00'));

        $this->approve($id)->assertOk()->assertJsonPath('data.decidedAt', '2026-12-07T10:00:00+00:00');
    }

    public function test_rejecting_keeps_the_reason_and_runs_nothing(): void
    {
        $model = $this->fakeModel($this->proposes(), new AssistantMessage('Entendido, propongo otro plan.'));
        $id = $this->propose();

        $this->postJson("/api/plans/{$id}/reject", ['reason' => 'Solo el formulario de contacto'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejectionReason', 'Solo el formulario de contacto');

        $this->assertSame(0, ExecutionPlan::query()->count());
        $this->assertStringContainsString('Solo el formulario de contacto', $this->toolResultSentTo($model));
    }
    public function test_a_plan_already_decided_cannot_be_decided_again(): void
    {
        $this->fakeModel($this->proposes(), new AssistantMessage('Entendido.'));
        $id = $this->propose();
        $this->postJson("/api/plans/{$id}/reject")->assertOk();

        $this->approve($id)
            ->assertConflict()
            ->assertExactJson(['error' => ['code' => 'PLAN_NOT_PENDING', 'message' => 'Este plan ya no está pendiente de aprobación.']]);
        $this->postJson("/api/plans/{$id}/reject")->assertConflict();
    }
    public function test_a_permission_revoked_while_waiting_blocks_the_approval(): void
    {
        $model = $this->fakeModel($this->proposes());
        $id = $this->propose();
        $this->luis->repositories()->detach(Repository::query()->where('slug', 'web')->value('id'));

        $this->getJson("/api/plans/{$id}")->assertJsonPath('data.canApprove', false);
        $this->approve($id)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'PLAN_NOT_APPROVABLE')
            ->assertJsonPath('error.details.code', 'PERMISOS_PLAN_RECHAZADOS')
            ->assertJsonPath('error.details.etapas.0.motivos.0.codigo', 'DESTINO_NO_AUTORIZADO');

        // Sigue pendiente y el turno no se retomó.
        $this->getJson("/api/plans/{$id}")->assertJsonPath('data.status', 'pending_approval');
        $model->assertCallCount(1);
    }
    public function test_a_blocked_approval_is_logged_and_checking_the_card_is_not(): void
    {
        $this->fakeModel($this->proposes());
        $id = $this->propose();
        $this->luis->repositories()->detach(Repository::query()->where('slug', 'web')->value('id'));
        $logged = [];
        Log::listen(function (MessageLogged $log) use (&$logged) {
            if ($log->message === 'Plan rechazado') {
                $logged[] = $log->context;
            }
        });

        // La tarjeta pide el plan cada 1,5 s y también lo valida (canApprove): eso no se anota.
        $this->getJson("/api/plans/{$id}")->assertJsonPath('data.canApprove', false);
        $this->approve($id)->assertForbidden();

        $this->assertCount(1, $logged);
        $this->assertSame([
            'tenant' => 'yomar',
            'usuario' => $this->luis->id,
            'conversacion' => PlanProposal::query()->sole()->conversacion_id,
            'pipeline' => 'web-1',
            'momento' => 'aprobar',
            'codigo' => 'PERMISOS_PLAN_RECHAZADOS',
        ], Arr::except($logged[0], 'detalles'));
        $this->assertSame('DESTINO_NO_AUTORIZADO', $logged[0]['detalles']['etapas'][0]['motivos'][0]['codigo']);
    }

    public function test_without_plan_approve_the_owner_sees_the_plan_but_cannot_approve_it(): void
    {
        $model = $this->fakeModel($this->proposes());
        $id = $this->propose();
        Permission::query()->where('name', 'plan.approve')->sole()->roles()->detach();

        $this->getJson("/api/plans/{$id}")->assertOk()->assertJsonPath('data.canApprove', false);
        $this->approve($id)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'PLAN_NOT_APPROVABLE')
            ->assertJsonPath('error.details.etapas.0.motivos.0.codigo', 'APROBACION_NO_AUTORIZADA');

        $this->getJson("/api/plans/{$id}")->assertJsonPath('data.status', 'pending_approval');
        $model->assertCallCount(1);
    }

    public function test_the_conversation_lists_its_plans_most_recent_first(): void
    {
        $this->fakeModel($this->proposes(), new AssistantMessage('Entendido.'), $this->proposes('web-2', 'call-2'));
        $first = $this->propose();
        $conversation = PlanProposal::query()->findOrFail($first)->conversacion_id;
        $this->postJson("/api/plans/{$first}/reject")->assertOk();
        $second = $this->propose($conversation);

        $this->getJson("/api/conversations/{$conversation}/plans")
            ->assertOk()
            ->assertJsonPath('data.*.id', [$second, $first])
            ->assertJsonPath('data.*.status', ['pending_approval', 'rejected']);
    }
    public function test_listing_the_plans_of_a_conversation_does_not_query_once_per_plan(): void
    {
        $conversation = Conversation::factory()->for($this->luis)->create();
        $this->approvedPlan($conversation);
        $withOne = $this->queriesToList($conversation, 1);

        $this->approvedPlan($conversation);
        $this->approvedPlan($conversation);

        $this->assertSame($withOne, $this->queriesToList($conversation, 3));
    }
    public function test_a_plan_waiting_for_approval_has_no_activity(): void
    {
        $this->fakeModel($this->proposes());
        $id = $this->propose();

        $this->getJson("/api/plans/{$id}/events?after=0")
            ->assertOk()
            ->assertExactJson(['data' => []]);
    }
    public function test_the_owner_cancels_a_running_plan_and_repeating_it_changes_nothing(): void
    {
        Queue::fake();
        $this->fakeModel($this->proposes(), new AssistantMessage('En marcha.'));
        $id = $this->propose();
        $this->approve($id)->assertOk();

        foreach (range(1, 2) as $time) {
            $this->postJson("/api/plans/{$id}/cancel")
                ->assertOk()
                ->assertJsonPath('data.status', 'cancelled')
                ->assertJsonPath('data.tasks.0.status', 'cancelled');
        }

        $this->assertNotNull($this->getJson("/api/plans/{$id}")->json('data.finishedAt'));
    }
    public function test_cancelling_a_plan_that_is_not_running_returns_409(): void
    {
        $this->fakeModel($this->proposes(), new AssistantMessage('Formulario actualizado.'), new AssistantMessage('Listo.'));
        $id = $this->propose();

        $this->postJson("/api/plans/{$id}/cancel")->assertConflict()->assertJsonPath('error.code', 'PLAN_NOT_RUNNING');
        $this->getJson("/api/plans/{$id}")->assertJsonPath('data.status', 'pending_approval');
        $this->approve($id)->assertOk();

        $this->postJson("/api/plans/{$id}/cancel")->assertConflict()->assertJsonPath('error.code', 'PLAN_NOT_RUNNING');
        $this->getJson("/api/plans/{$id}")->assertJsonPath('data.status', 'completed');
    }
    public function test_the_plan_of_another_member_does_not_exist(): void
    {
        $this->fakeModel($this->proposes());
        $id = $this->propose();
        Passport::actingAs(User::query()->where('email', 'demo@example.com')->firstOrFail());

        $this->getJson("/api/plans/{$id}")->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
        $this->getJson("/api/plans/{$id}/events")->assertNotFound();
        $this->approve($id)->assertNotFound();
        $this->postJson("/api/plans/{$id}/cancel")->assertNotFound();
        $this->assertSame('pendiente', PlanProposal::query()->sole()->estado->value);
    }
    /** Pide un cambio por el chat y devuelve el id del evento `plan`. */
    /** Un plan aprobado y registrado, con su etapa terminada. */
    private function approvedPlan(Conversation $conversation): void
    {
        $proposal = PlanProposal::factory()->for($conversation)->create();
        $proposal->forceFill(['estado' => PlanProposalStatus::Approved])->save();
        $execution = ExecutionPlan::query()->create([
            'conversacion_id' => $conversation->id, 'pipeline_id' => $proposal->pipeline_id,
            'huella' => PlanRegistry::fingerprint($proposal->plan), 'plan' => $proposal->plan, 'validacion' => [],
        ]);
        $execution->stages()->create(['etapa_id' => 'web', 'agente' => 'coder', 'repositorio' => 'web', 'prompt' => 'Actualiza el formulario', 'rutas' => ['src/'], 'depende_de' => []])
            ->forceFill(['estado' => StageStatus::Completed])->save();
    }
    /** Las consultas que hace GET /api/conversations/{id}/plans. */
    private function queriesToList(Conversation $conversation, int $plans): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson("/api/conversations/{$conversation->id}/plans")->assertOk()
            ->assertJsonCount($plans, 'data')
            ->assertJsonPath('data.0.tasks.0.status', 'completed');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }
    private function propose(?string $conversationId = null): int
    {
        $events = self::events($this->postJson('/api/chat', ['message' => 'Actualiza la web', 'conversationId' => $conversationId]));
        $plans = array_values(array_filter($events, fn (array $event) => $event[0] === 'plan'));
        $this->assertCount(1, $plans);

        return $plans[0][1]['id'];
    }
    private function approve(int $id): TestResponse
    {
        return $this->postJson("/api/plans/{$id}/approve");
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
