<?php

namespace Tests\Feature\Agent;

use App\Enums\PlanProposalStatus;
use App\Enums\PlanStatus;
use App\Enums\StageStatus;
use App\Jobs\RunStageJob;
use App\Models\AgentRun;
use App\Models\Conversation;
use App\Models\ExecutionPlan;
use App\Models\Permission;
use App\Models\PlanProposal;
use App\Models\Repository;
use App\Models\Tenant;
use App\Models\User;
use App\Neuron\ConversationTurn;
use App\Plans\Exceptions\PlanError;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Testing\RequestRecord;
use NeuronAI\Tools\ToolCall;
use Tests\Concerns\InteractsWithTenants;
use Tests\Concerns\ReadsServerEvents;
use Tests\TestCase;

/**
 * El agente propone un plan con `registrar_plan`. Si Laravel lo valida, el turno queda en pausa (guardado
 * en `ejecuciones_agente`) hasta que el usuario lo apruebe o lo rechace en otra petición; solo un plan
 * aprobado se registra. Un plan inválido vuelve al modelo sin pasar por el usuario.
 *
 * Con los datos del seeder, luis tiene el agente coder y los repos api (por rol) y web (directo).
 */
class PlanApprovalTest extends TestCase
{
    use InteractsWithTenants, ReadsServerEvents;
    private User $luis;
    private Conversation $conversation;
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndEnterYomar();
        $this->luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->giveAiKey($this->luis);
        $this->conversation = Conversation::factory()->for($this->luis)->create();
        Passport::actingAs($this->luis);
    }
    public function test_a_valid_plan_waits_for_the_user_and_is_registered_once_approved(): void
    {
        // La cola de los tests es síncrona: la etapa del plan corre al aprobarlo, antes de que el agente responda.
        $model = $this->fakeModel(
            $this->proposes($this->plan()),
            new AssistantMessage('Formulario actualizado.'),
            new AssistantMessage('Listo, el plan quedó registrado.'),
        );

        $this->chat($this->conversation, 'Actualiza la web');

        // En pausa: nada registrado todavía, y la pausa vive en la base, no en el proceso.
        $this->assertSame(['call-1', $this->plan()], [$this->pending()->accion_id, $this->pending()->plan]);
        $this->assertSame(0, ExecutionPlan::query()->count());
        $this->assertGreaterThan(0, AgentRun::query()->count());
        $model->assertCallCount(1);

        $this->approve()->assertOk();

        $plan = ExecutionPlan::query()->sole();
        $this->assertSame(['web-1', $this->conversation->id], [$plan->pipeline_id, $plan->conversacion_id]);
        $this->assertStringContainsString('"registrado":true', $this->toolResultSentTo($model));
        $this->assertSame([StageStatus::Completed], $plan->stages()->pluck('estado')->all());
        $this->assertSame('Listo, el plan quedó registrado.', $this->lastAnswer());
        $this->assertSame(0, Tenant::query()->findOrFail('otro-tenant')->run(fn () => ExecutionPlan::query()->count()));
    }

    public function test_a_second_plan_is_proposed_and_approved_while_the_first_one_is_still_running(): void
    {
        // Las etapas quedan en la cola sin correr: el plan A sigue en curso todo el test.
        Queue::fake();
        $planB = ['pipelineId' => 'api-1', 'stages' => [
            ['id' => 'api', 'prompt' => 'Expón el endpoint', 'agent' => 'coder', 'repository' => 'api', 'dependsOn' => [], 'paths' => ['src/']],
        ]];
        $this->fakeModel(
            $this->proposes($this->plan()),
            new AssistantMessage('Plan A en marcha.'),
            new ToolCallMessage(null, [new ToolCall('registrar_plan', 'call-2', $planB)]),
            new AssistantMessage('Plan B en marcha.'),
        );
        $this->chat($this->conversation, 'Actualiza la web');
        $this->approve()->assertOk();

        $this->chat($this->conversation, 'Mientras tanto, expón el endpoint en la api');
        $this->approve()->assertOk();

        $this->assertSame('Plan B en marcha.', $this->lastAnswer());
        $this->assertSame(
            ['api-1' => PlanStatus::Running, 'web-1' => PlanStatus::Running],
            ExecutionPlan::query()->orderBy('pipeline_id')->pluck('estado', 'pipeline_id')->all(),
        );
        Queue::assertPushed(RunStageJob::class, 2);
    }

    public function test_the_conversation_shows_its_plans_with_the_progress_of_each_stage(): void
    {
        $this->fakeModel($this->proposes($this->plan()), new AssistantMessage('Formulario actualizado.'), new AssistantMessage('Listo.'));
        $this->chat($this->conversation, 'Actualiza la web');
        $this->approve()->assertOk();

        $this->getJson("/api/conversations/{$this->conversation->id}/plans")
            ->assertOk()
            ->assertJsonPath('data.0.title', 'web-1')
            ->assertJsonPath('data.0.status', 'completed')
            ->assertJsonPath('data.0.tasks.0.key', 'web')
            ->assertJsonPath('data.0.tasks.0.status', 'completed')
            ->assertJsonPath('data.0.tasks.0.summary', 'Formulario actualizado.');

        Passport::actingAs(User::factory()->create());
        $this->getJson("/api/conversations/{$this->conversation->id}/plans")->assertNotFound();
    }

    public function test_a_rejected_plan_is_not_registered_and_the_model_receives_the_reason(): void
    {
        $model = $this->fakeModel($this->proposes($this->plan()), new AssistantMessage('Entendido, lo replanteo.'));
        $this->chat($this->conversation, 'Actualiza la web');

        $this->postJson("/api/plans/{$this->pending()->id}/reject", ['reason' => 'Primero revisa la API'])->assertOk();

        $this->assertSame('Entendido, lo replanteo.', $this->lastAnswer());
        $this->assertSame(0, ExecutionPlan::query()->count());
        $this->assertStringContainsString('Primero revisa la API', $this->toolResultSentTo($model));
    }

    public function test_an_invalid_plan_goes_back_to_the_model_without_asking_the_user(): void
    {
        $model = $this->fakeModel($this->proposes($this->plan(agent: 'revisor')), new AssistantMessage('No tienes el agente revisor.'));

        $events = $this->chat($this->conversation, 'Revisa la web');

        $this->assertSame('No tienes el agente revisor.', self::answer($events));
        $this->assertNotContains('plan', array_column($events, 0));
        $this->assertSame([0, 0], [PlanProposal::query()->count(), ExecutionPlan::query()->count()]);
        $this->assertStringContainsString('PERMISOS_PLAN_RECHAZADOS', $this->toolResultSentTo($model));
    }

    public function test_a_plan_laravel_rejects_is_logged_with_its_user_and_reason(): void
    {
        $this->fakeModel($this->proposes($this->plan(agent: 'revisor')), new AssistantMessage('No tienes el agente revisor.'));
        $logged = [];
        Log::listen(function (MessageLogged $log) use (&$logged) {
            if ($log->message === 'Plan rechazado') {
                $logged[] = $log->context;
            }
        });

        $this->chat($this->conversation, 'Revisa la web');

        $this->assertCount(1, $logged);
        $this->assertSame([
            'tenant' => 'yomar',
            'usuario' => $this->luis->id,
            'conversacion' => $this->conversation->id,
            'pipeline' => 'web-1',
            'momento' => 'registrar',
            'codigo' => 'PERMISOS_PLAN_RECHAZADOS',
        ], Arr::except($logged[0], 'detalles'));
        $this->assertSame('AGENTE_NO_AUTORIZADO', $logged[0]['detalles']['etapas'][0]['motivos'][0]['codigo']);
    }

    public function test_a_permission_revoked_while_waiting_makes_the_approved_plan_fail(): void
    {
        $model = $this->fakeModel($this->proposes($this->plan()), new AssistantMessage('Ya no tienes acceso a web.'));
        $this->chat($this->conversation, 'Actualiza la web');
        $this->luis->repositories()->detach(Repository::query()->where('slug', 'web')->value('id'));

        // Directo al turno: la API ya lo frena antes (PlanTest); aquí se prueba la segunda validación.
        app(ConversationTurn::class)->decide($this->conversation, [['id' => 'call-1', 'decision' => 'aprobar']]);

        $this->assertSame(0, ExecutionPlan::query()->count());
        $this->assertStringContainsString('DESTINO_NO_AUTORIZADO', $this->toolResultSentTo($model));
    }

    public function test_plan_approve_revoked_while_waiting_makes_the_approved_plan_fail(): void
    {
        $model = $this->fakeModel($this->proposes($this->plan()), new AssistantMessage('No puedes aprobarlo.'));
        $this->chat($this->conversation, 'Actualiza la web');
        Permission::query()->where('name', 'plan.approve')->sole()->roles()->detach();

        // Directo al turno: la API ya lo frena antes (PlanTest); aquí se prueba la segunda validación.
        app(ConversationTurn::class)->decide($this->conversation, [['id' => 'call-1', 'decision' => 'aprobar']]);

        $this->assertSame(0, ExecutionPlan::query()->count());
        $this->assertStringContainsString('APROBACION_NO_AUTORIZADA', $this->toolResultSentTo($model));
    }

    public function test_deleting_a_conversation_also_deletes_its_paused_turn_and_no_other(): void
    {
        $other = Conversation::factory()->for($this->luis)->create();
        $this->fakeModel($this->proposes($this->plan()), $this->proposes($this->plan()));
        $this->chat($this->conversation, 'Actualiza la web');
        $this->chat($other, 'Actualiza la web');

        $this->deleteJson("/api/conversations/{$this->conversation->id}")->assertNoContent();

        // NeuronAI guarda cada ejecución bajo el id de su conversación, en hexadecimal.
        $this->assertSame([bin2hex($other->id)], AgentRun::query()->distinct()->pluck('partition')->all());
    }

    public function test_a_new_message_while_a_plan_waits_discards_it_and_the_agent_replans(): void
    {
        $model = $this->fakeModel(
            $this->proposes($this->plan()),
            new ToolCallMessage(null, [new ToolCall('registrar_plan', 'call-2', ['pipelineId' => 'web-2'] + $this->plan())]),
        );
        $this->chat($this->conversation, 'Actualiza la web');
        $first = $this->pending();

        $events = $this->chat($this->conversation, 'Apruebo, pero primero la API');

        // El mensaje no aprueba nada: el plan se descarta con esa indicación y queda otro esperando.
        $this->assertSame([PlanProposalStatus::Rejected, 'Apruebo, pero primero la API'], [$first->refresh()->estado, $first->motivo]);
        $this->assertSame('web-2', $this->pending()->pipeline_id);
        $this->assertContains(['plan', ['id' => $this->pending()->id]], $events);
        $this->assertSame(0, ExecutionPlan::query()->count());
        $this->assertStringContainsString('Apruebo, pero primero la API', $this->toolResultSentTo($model));
        $messages = $this->getJson("/api/conversations/{$this->conversation->id}/messages")->json('data');
        $this->assertSame(['user', 'assistant', 'user', 'assistant'], array_column($messages, 'role'));
        $this->assertSame('Apruebo, pero primero la API', $messages[2]['content']);
    }

    public function test_a_long_message_can_discard_a_plan(): void
    {
        $this->fakeModel($this->proposes($this->plan()), new AssistantMessage('Entendido.'));
        $this->chat($this->conversation, 'Actualiza la web');
        $long = str_repeat('a', 5000);

        $this->assertSame('Entendido.', self::answer($this->chat($this->conversation, $long)));

        $this->assertSame(PlanProposalStatus::Rejected, PlanProposal::query()->sole()->estado);
        $this->assertSame($long, $this->getJson("/api/conversations/{$this->conversation->id}/messages")->json('data.2.content'));
    }

    public function test_a_model_failure_after_discarding_a_plan_leaves_the_conversation_usable(): void
    {
        $model = $this->fakeModel($this->proposes($this->plan()));
        $this->chat($this->conversation, 'Actualiza la web');

        $failed = self::events($this->postJson('/api/chat', ['message' => 'Cámbialo', 'conversationId' => $this->conversation->id]));

        $this->assertSame('error', end($failed)[0]);
        $this->assertSame(PlanProposalStatus::Rejected, PlanProposal::query()->sole()->estado);
        $model->addResponses(new AssistantMessage('Ahora sí.'));
        $this->assertSame('Ahora sí.', self::answer($this->chat($this->conversation, 'Sigue')));
    }

    public function test_a_model_failure_after_approving_a_plan_leaves_it_approved_and_running(): void
    {
        Queue::fake();
        $model = $this->fakeModel($this->proposes($this->plan()));
        $this->chat($this->conversation, 'Actualiza la web');

        $this->approve()->assertStatus(502);

        $this->assertSame(PlanProposalStatus::Approved, PlanProposal::query()->sole()->estado);
        $this->assertSame(PlanStatus::Running, ExecutionPlan::query()->sole()->estado);
        Queue::assertPushed(RunStageJob::class, 1);
        $model->addResponses(new AssistantMessage('Ahora sí.'));
        $this->assertSame('Ahora sí.', self::answer($this->chat($this->conversation, 'Sigue')));
    }

    public function test_a_model_failure_after_rejecting_a_plan_leaves_it_rejected_with_its_reason(): void
    {
        $this->fakeModel($this->proposes($this->plan()));
        $this->chat($this->conversation, 'Actualiza la web');

        $this->postJson("/api/plans/{$this->pending()->id}/reject", ['reason' => 'Primero la API'])->assertStatus(502);

        $plan = PlanProposal::query()->sole();
        $this->assertSame([PlanProposalStatus::Rejected, 'Primero la API'], [$plan->estado, $plan->motivo]);
    }

    public function test_a_different_plan_with_a_used_name_goes_back_to_the_model_without_asking_the_user(): void
    {
        Queue::fake();
        $other = $this->plan();
        $other['stages'][0]['prompt'] = 'Otra tarea';
        $model = $this->fakeModel(
            $this->proposes($this->plan()),
            new AssistantMessage('En marcha.'),
            new ToolCallMessage(null, [new ToolCall('registrar_plan', 'call-2', $other)]),
            new AssistantMessage('Uso otro nombre.'),
        );
        $this->chat($this->conversation, 'Actualiza la web');
        $this->approve()->assertOk();

        $events = $this->chat($this->conversation, 'Haz otra cosa');

        $this->assertNotContains('plan', array_column($events, 0));
        $this->assertSame([1, 1], [PlanProposal::query()->count(), ExecutionPlan::query()->count()]);
        $this->assertStringContainsString('PLAN_CONFLICTIVO', $this->toolResultSentTo($model));
        Queue::assertPushed(RunStageJob::class, 1);
    }

    public function test_two_different_plans_with_the_same_name_in_one_message_do_not_share_their_state(): void
    {
        Queue::fake();
        $other = $this->plan();
        $other['stages'][0]['prompt'] = 'Otra tarea';
        $this->fakeModel(
            new ToolCallMessage(null, [new ToolCall('registrar_plan', 'call-1', $this->plan()), new ToolCall('registrar_plan', 'call-2', $other)]),
            new AssistantMessage('Uno se registró.'),
        );
        $this->chat($this->conversation, 'Actualiza la web');

        app(ConversationTurn::class)->decide($this->conversation, [['id' => 'call-1', 'decision' => 'aprobar'], ['id' => 'call-2', 'decision' => 'aprobar']]);

        $this->assertSame(
            ['call-1' => 'running', 'call-2' => 'failed'],
            PlanProposal::query()->orderBy('id')->get()->mapWithKeys(fn (PlanProposal $plan) => [$plan->accion_id => $this->getJson("/api/plans/{$plan->id}")->json('data.status')])->all(),
        );
    }

    public function test_repeating_a_finished_plan_does_not_say_that_it_is_running(): void
    {
        $model = $this->fakeModel(
            $this->proposes($this->plan()),
            new AssistantMessage('Formulario actualizado.'),
            new AssistantMessage('Listo.'),
            new ToolCallMessage(null, [new ToolCall('registrar_plan', 'call-2', $this->plan())]),
            new AssistantMessage('Ya estaba hecho.'),
        );
        $this->chat($this->conversation, 'Actualiza la web');
        $this->approve()->assertOk();

        $this->chat($this->conversation, 'Repítelo');
        $this->approve()->assertOk();

        $this->assertStringContainsString('"enEjecucion":false', $this->toolResultSentTo($model));
    }

    public function test_a_model_failure_after_approving_keeps_the_decision_and_the_answer_continues(): void
    {
        Queue::fake();
        $model = $this->fakeModel($this->proposes($this->plan()));
        $this->chat($this->conversation, 'Actualiza la web');

        $this->approve()->assertStatus(502);

        $this->assertSame(PlanProposalStatus::Approved, PlanProposal::query()->sole()->estado);
        $this->assertSame(PlanStatus::Running, ExecutionPlan::query()->sole()->estado);
        $model->addResponses(new AssistantMessage('El plan empezó.'));
        $events = self::events($this->postJson("/api/conversations/{$this->conversation->id}/resume")->assertOk());

        $this->assertSame('El plan empezó.', self::answer($events));
        $this->assertSame(1, ExecutionPlan::query()->count());
        Queue::assertPushed(RunStageJob::class, 1);
    }

    public function test_a_decision_the_process_did_not_write_down_is_recovered(): void
    {
        Queue::fake();
        $model = $this->fakeModel($this->proposes($this->plan()));
        $this->chat($this->conversation, 'Actualiza la web');
        $this->approve()->assertStatus(502);
        // El proceso murió antes de anotar la decisión.
        PlanProposal::query()->update(['estado' => PlanProposalStatus::Pending, 'decidido_en' => null]);
        $model->addResponses(new AssistantMessage('El plan empezó.'));

        self::events($this->postJson("/api/conversations/{$this->conversation->id}/resume")->assertOk());

        $this->assertSame(PlanProposalStatus::Approved, PlanProposal::query()->sole()->estado);
    }

    public function test_a_plan_whose_stages_cannot_be_created_is_not_registered(): void
    {
        Exceptions::fake();
        $this->fakeModel($this->proposes($this->plan()), new AssistantMessage('No pude.'));
        $this->chat($this->conversation, 'Actualiza la web');
        DB::statement('drop table etapas_ejecucion cascade');

        app(ConversationTurn::class)->decide($this->conversation, [['id' => 'call-1', 'decision' => 'aprobar']]);

        $this->assertSame(0, ExecutionPlan::query()->count());
    }

    public function test_a_waiting_plan_is_not_resumed(): void
    {
        $this->fakeModel($this->proposes($this->plan()));
        $this->chat($this->conversation, 'Actualiza la web');

        $this->postJson("/api/conversations/{$this->conversation->id}/resume")->assertConflict()->assertJsonPath('error.code', 'AWAITING_APPROVAL');

        $this->assertSame(PlanProposalStatus::Pending, PlanProposal::query()->sole()->estado);
    }

    public function test_a_decision_without_anything_pending_is_rejected(): void
    {
        $this->fakeModel(new AssistantMessage('Hola'));
        $this->chat($this->conversation, 'Hola');

        $this->expectExceptionObject(PlanError::notPending());

        app(ConversationTurn::class)->decide($this->conversation, [['id' => 'call-1', 'decision' => 'aprobar']]);
    }

    public function test_a_decision_for_something_that_is_not_pending_is_rejected(): void
    {
        $this->fakeModel($this->proposes($this->plan()));
        $this->chat($this->conversation, 'Actualiza la web');

        $this->expectExceptionObject(PlanError::notPending());

        app(ConversationTurn::class)->decide($this->conversation, [['id' => 'otra', 'decision' => 'aprobar']]);
    }

    public function test_the_model_only_sees_the_agents_and_repositories_of_the_user(): void
    {
        $model = $this->fakeModel(new AssistantMessage('Hola'));

        $this->chat($this->conversation, 'Hola');

        $model->assertSent(function (RequestRecord $record) {
            $stage = $record->tools[0]->getInputSchema()['properties']->stages->items->properties;

            return $record->tools[0]->getName() === 'registrar_plan'
                && $stage->agent->enum === ['coder']
                && $stage->repository->enum === ['api', 'web'];
        });
    }

    public function test_a_tool_the_model_invents_goes_back_to_it_as_an_error_and_the_turn_continues(): void
    {
        $model = $this->fakeModel(
            new ToolCallMessage(null, [new ToolCall('borrar_repositorio', 'call-1', ['repository' => 'web'])]),
            new AssistantMessage('Esa herramienta no existe; no puedo borrar repositorios.'),
        );

        $events = $this->chat($this->conversation, 'Borra la web');

        $this->assertSame('Esa herramienta no existe; no puedo borrar repositorios.', self::answer($events));
        $this->assertStringContainsString('borrar_repositorio is not registered', $this->toolResultSentTo($model));
    }

    public function test_an_internal_failure_of_the_tool_is_reported_and_the_model_gets_no_details(): void
    {
        Exceptions::fake();
        $model = $this->fakeModel($this->proposes($this->plan()), new AssistantMessage('No pude registrar el plan.'));
        $this->chat($this->conversation, 'Actualiza la web');
        // La base falla justo al registrar las etapas del plan aprobado.
        DB::statement('drop table etapas_ejecucion cascade');

        app(ConversationTurn::class)->decide($this->conversation, [['id' => 'call-1', 'decision' => 'aprobar']]);

        $this->assertSame('No pude registrar el plan.', $this->lastAnswer());
        $result = $this->toolResultSentTo($model);
        $this->assertStringContainsString('falló por un error interno', $result);
        $this->assertStringNotContainsString('etapas_ejecucion', $result);
        Exceptions::assertReported(QueryException::class);
    }

    private function pending(): PlanProposal
    {
        return PlanProposal::query()->where('estado', PlanProposalStatus::Pending)->sole();
    }

    private function approve(): TestResponse
    {
        return $this->postJson("/api/plans/{$this->pending()->id}/approve");
    }

    /** Lo último que el agente dejó escrito en la conversación. */
    private function lastAnswer(): string
    {
        return last($this->getJson("/api/conversations/{$this->conversation->id}/messages")->assertOk()->json('data'))['content'];
    }

    private function proposes(array $plan): ToolCallMessage
    {
        return new ToolCallMessage(null, [new ToolCall('registrar_plan', 'call-1', $plan)]);
    }
    /** El resultado de la herramienta que el modelo recibió en su última llamada. */
    private function toolResultSentTo(FakeAIProvider $model): string
    {
        $messages = $model->getRecorded()[array_key_last($model->getRecorded())]->messages;
        $results = array_values(array_filter($messages, fn ($message) => $message instanceof ToolResultMessage));

        return (string) end($results)->getToolCalls()[0]->getResult();
    }
    /** @return array<string, mixed> */
    private function plan(string $agent = 'coder'): array
    {
        return ['pipelineId' => 'web-1', 'stages' => [
            ['id' => 'web', 'prompt' => 'Actualiza el formulario', 'agent' => $agent, 'repository' => 'web', 'dependsOn' => [], 'paths' => ['src/']],
        ]];
    }
}
