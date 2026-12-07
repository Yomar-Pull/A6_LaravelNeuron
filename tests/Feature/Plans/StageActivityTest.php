<?php

namespace Tests\Feature\Plans;

use App\Enums\StageStatus;
use App\Events\PlanActivity;
use App\Models\AiKey;
use App\Models\Conversation;
use App\Models\ExecutionStage;
use App\Models\PlanProposal;
use App\Models\Repository;
use App\Models\StageEvent;
use App\Models\Tenant;
use App\Models\User;
use App\Neuron\RunContext;
use App\Permissions\UserCatalog;
use App\Plans\PlanExecution;
use App\Plans\PlanRegistry;
use App\Plans\PlanValidator;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ContentBlocks\ReasoningContent;
use NeuronAI\Chat\Messages\ContentBlocks\TextContent;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Tools\ToolCall;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** T11: el estado y los reintentos de cada etapa, y su avance solo para el dueño del plan. */
class StageActivityTest extends TestCase
{
    use InteractsWithTenants;

    private Tenant $tenant;

    private User $luis;

    private Conversation $conversation;

    private PlanProposal $proposal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->seedAndEnterYomar();
        $this->luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->giveAiKey($this->luis);
        $this->conversation = Conversation::factory()->for($this->luis)->create();
        Passport::actingAs($this->luis);
    }

    public function test_the_owner_sees_what_the_stage_thought_did_and_answered_in_order(): void
    {
        // Una carpeta que existe pero no tiene `src`: el comando se rechaza y la etapa sigue.
        Repository::query()->where('slug', 'api')->update(['ruta_raiz' => $this->repositoriesFolder()]);
        $this->fakeModel(
            new ToolCallMessage(null, [new ToolCall('ejecutar_comando', 'c1', ['comando' => 'git_diff', 'argumentos' => ['src']])]),
            new AssistantMessage([new ReasoningContent('Reviso el cambio.'), new TextContent('Listo.')]),
        );

        $this->startPlan();

        $events = $this->events()->json('data');
        $this->assertSame(
            [['phase', ['phase' => 'working']], ['tool', ['message' => 'git_diff src', 'ok' => false, 'error' => 'RUTA_NO_AUTORIZADA: La ruta tiene que existir y estar dentro de las rutas de la etapa.']], ['thinking', ['text' => 'Reviso el cambio.']], ['message', ['text' => 'Listo.']]],
            array_map(fn (array $event) => [$event['type'], $event['detail']], $events),
        );
        $this->assertSame(['api', 1, 'ejecutar_comando'], [$events[1]['task'], $events[1]['attempt'], $events[1]['tool']]);
        $this->assertSame([$events[3]], $this->events($events[2]['id'])->json('data'));
    }

    public function test_the_activity_of_another_member_does_not_exist(): void
    {
        $this->fakeModel(new AssistantMessage('Listo.'));
        $this->startPlan();
        Passport::actingAs(User::query()->where('email', 'demo@example.com')->firstOrFail());

        $this->events()->assertNotFound();
    }

    public function test_the_activity_is_published_only_in_the_channel_of_the_owner(): void
    {
        Event::fake([PlanActivity::class]);
        $this->fakeModel(new AssistantMessage('Listo.'));

        $this->startPlan();

        Event::assertDispatchedTimes(PlanActivity::class, StageEvent::query()->count());
        Event::assertDispatched(PlanActivity::class, fn (PlanActivity $event) => $event->broadcastWith()['planId'] === $this->proposal->id
            && $event->broadcastOn()[0]->name === "private-tenant.{$this->tenant->id}.user.{$this->luis->id}");
    }

    public function test_the_activity_goes_to_the_plan_that_runs_and_not_to_another_with_the_same_name(): void
    {
        Event::fake([PlanActivity::class]);
        $this->fakeModel(new AssistantMessage('Listo.'));
        $this->startPlan();
        PlanProposal::factory()->create(['conversacion_id' => $this->conversation->id, 'pipeline_id' => 'uno', 'plan' => ['pipelineId' => 'uno', 'stages' => []]]);

        $event = new PlanActivity(StageEvent::query()->firstOrFail());

        $this->assertSame($this->proposal->id, $event->broadcastWith()['planId']);
    }

    public function test_without_a_websocket_server_the_activity_is_not_broadcast(): void
    {
        Event::fake([PlanActivity::class]);
        $this->fakeModel(new AssistantMessage('Listo.'));
        $this->startPlan();
        $event = new PlanActivity(StageEvent::query()->firstOrFail());

        config(['broadcasting.default' => 'reverb']);
        $this->assertTrue($event->broadcastWhen());

        config(['broadcasting.default' => 'log']);
        $this->assertFalse($event->broadcastWhen());
    }

    /** La etapa tiene a su dueño cargado desde que empezó: igual ve que lo suspendieron a mitad de camino. */
    public function test_a_suspended_owner_receives_no_more_activity(): void
    {
        Event::fake([PlanActivity::class]);
        $this->fakeModel(new AssistantMessage('Listo.'));
        $this->startPlan();
        config(['broadcasting.default' => 'reverb']);
        $stored = StageEvent::query()->firstOrFail();
        $stored->setRelation('stage', ExecutionStage::query()->with('plan.conversation.user')->findOrFail($stored->etapa_ejecucion_id));

        User::query()->whereKey($this->luis->id)->update(['estado' => 'suspendido']);

        $this->assertFalse((new PlanActivity($stored))->broadcastWhen());
    }

    public function test_a_failed_attempt_is_retried_counted_and_then_completes(): void
    {
        config(['queue.default' => 'database']);
        // Sin respuestas, el proveedor falso falla como uno caído.
        $model = $this->fakeModel();
        $this->startPlan();

        $this->work();

        $stage = ExecutionStage::query()->sole();
        $this->assertSame([StageStatus::Retrying, 1], [$stage->estado, $stage->intentos]);
        $this->assertEqualsWithDelta(10, now()->diffInSeconds($stage->proximo_reintento_en), 2);
        $task = $this->getJson("/api/plans/{$this->proposal->id}")->json('data.tasks.0');
        $this->assertSame(['retrying', 1, 3], [$task['status'], $task['attempts'], $task['maxAttempts']]);

        $this->travel(15)->seconds();
        $model->addResponses(new AssistantMessage('Ahora sí.'));
        $this->work();

        $stage->refresh();
        $this->assertSame([StageStatus::Completed, 2, null], [$stage->estado, $stage->intentos, $stage->proximo_reintento_en]);
        $this->assertSame(['phase', 'retry', 'phase', 'message'], StageEvent::query()->orderBy('id')->pluck('tipo')->all());
        $this->assertSame(['next' => 2, 'of' => 3, 'seconds' => 10], StageEvent::query()->where('tipo', 'retry')->sole()->detalle);
    }

    public function test_after_the_last_attempt_the_stage_fails_once_with_a_reason_without_internal_details(): void
    {
        config(['queue.default' => 'database']);
        $this->fakeModel();
        $this->startPlan();

        foreach (range(1, 3) as $attempt) {
            $this->work();
            $this->travel(65)->seconds();
        }

        $stage = ExecutionStage::query()->sole();
        $this->assertSame([StageStatus::Failed, 3, 'El agente no pudo completar la etapa.'], [$stage->estado, $stage->intentos, $stage->error]);
        $this->assertSame(['phase', 'retry', 'phase', 'retry', 'phase', 'error'], StageEvent::query()->orderBy('id')->pluck('tipo')->all());
    }

    public function test_a_reason_the_user_can_fix_is_shown(): void
    {
        $this->fakeModel();
        AiKey::query()->delete();

        $this->startPlan();

        $this->assertStringContainsString('clave', (string) ExecutionStage::query()->sole()->error);
    }

    private function startPlan(): void
    {
        $plan = ['pipelineId' => 'uno', 'stages' => [['id' => 'api', 'prompt' => 'Revisa', 'agent' => 'coder', 'repository' => 'api', 'dependsOn' => [], 'paths' => ['src/']]]];
        $this->proposal = PlanProposal::factory()->create(['conversacion_id' => $this->conversation->id, 'pipeline_id' => 'uno', 'plan' => $plan]);
        $this->proposal->forceFill(['estado' => 'aprobado'])->save();
        $context = RunContext::for($this->conversation);
        $validation = app(PlanValidator::class)->validate($plan, app(UserCatalog::class)->for($context->userId));
        app(PlanExecution::class)->start(app(PlanRegistry::class)->register($plan, $validation, $context));
    }

    /** Un worker atiende un job. */
    private function work(): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0]);
    }

    private function events(int $after = 0): TestResponse
    {
        return $this->getJson("/api/plans/{$this->proposal->id}/events?after={$after}");
    }
}
