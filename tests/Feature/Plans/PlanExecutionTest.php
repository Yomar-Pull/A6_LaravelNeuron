<?php

namespace Tests\Feature\Plans;

use App\Enums\PlanStatus;
use App\Enums\StageStatus;
use App\Exceptions\AccountSuspended;
use App\Jobs\RunStageJob;
use App\Models\Agent;
use App\Models\AgentMessage;
use App\Models\AgentRun;
use App\Models\AiKey;
use App\Models\Conversation;
use App\Models\ExecutionPlan;
use App\Models\ExecutionStage;
use App\Models\Permission;
use App\Models\StageEvent;
use App\Models\Tenant;
use App\Models\User;
use App\Neuron\Agents\StageAgent;
use App\Neuron\ConversationTurn;
use App\Neuron\Exceptions\StageError;
use App\Neuron\RunContext;
use App\Neuron\StopSignal;
use App\Permissions\UserCatalog;
use App\Plans\PlanExecution;
use App\Plans\PlanRegistry;
use App\Plans\PlanValidator;
use ArrayObject;
use Closure;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use NeuronAI\Agent\Events\AgentStartEvent;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Exceptions\HttpException;
use NeuronAI\Exceptions\ProviderException;
use NeuronAI\HttpClient\HttpRequest;
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Testing\RequestRecord;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Workflow\Executor\ExecutionRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Un plan aprobado corre por etapas: las que no dependen de nadie se encolan juntas (y corren a la
 * vez, cada una en su worker), y una etapa se encola cuando todas sus dependencias terminaron, una
 * sola vez. El plan de los tests: `api` y `web` en paralelo, `integrar` después de las dos.
 */
class PlanExecutionTest extends TestCase
{
    use InteractsWithTenants;
    private Tenant $tenant;
    private Conversation $conversation;
    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->seedAndEnterYomar();
        $luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->giveAiKey($luis);
        $this->conversation = Conversation::factory()->for($luis)->create();
    }
    public function test_independent_stages_are_queued_together_and_the_dependent_one_waits_for_both(): void
    {
        Queue::fake();
        $this->fakeModel(new AssistantMessage('API lista'), new AssistantMessage('Web lista'));

        $plan = $this->startPlan();

        $this->assertSame(['api', 'web'], $this->queuedStages());
        $this->assertSame(PlanStatus::Running, $plan->fresh()->estado);

        $this->runStage('api');
        $this->assertSame(['api', 'web'], $this->queuedStages());

        $this->runStage('web');
        $this->assertSame(['api', 'web', 'integrar'], $this->queuedStages());
    }
    public function test_a_queued_stage_whose_job_was_lost_is_queued_again_and_one_still_waiting_is_not_duplicated(): void
    {
        Queue::fake();
        $this->startPlan();
        // Redis perdió el job de `api` (y con él su bloqueo): la etapa quedó encolada sin nadie que la corra.
        (new UniqueLock(app(Repository::class)))->release($this->jobFor('api'));

        $this->artisan('etapas:reencolar')->assertSuccessful();

        $this->assertSame(['api', 'web', 'api'], $this->queuedStages());
        $this->assertSame(StageStatus::Pending, $this->stage('integrar')->estado);
    }
    public function test_each_stage_is_tagged_with_its_tenant_for_horizon(): void
    {
        Queue::fake();

        $this->startPlan();

        Queue::assertPushed(RunStageJob::class, fn (RunStageJob $job) => in_array("tenant:{$this->tenant->id}", $job->tags(), true));
    }
    public function test_a_stage_whose_dependencies_finish_twice_is_queued_only_once(): void
    {
        Queue::fake();
        $this->fakeModel(new AssistantMessage('API lista'), new AssistantMessage('Web lista'));
        $this->startPlan();
        $this->runStage('api');
        $this->runStage('web');

        // Como si las dos dependencias avisaran a la vez: la etapa ya salió de `pendiente`.
        app(PlanExecution::class)->complete($this->stage('web'), 'Web lista');
        app(PlanExecution::class)->start(ExecutionPlan::query()->sole());

        $this->assertSame(['api', 'web', 'integrar'], $this->queuedStages());
    }
    public function test_the_dependent_stage_works_with_the_results_of_its_dependencies(): void
    {
        $model = $this->fakeModel(new AssistantMessage('API lista'), new AssistantMessage('Web lista'), new AssistantMessage('Integrado'));

        $plan = $this->startPlan();

        $this->assertSame(PlanStatus::Completed, $plan->fresh()->estado);
        $this->assertSame(
            ['api' => 'API lista', 'integrar' => 'Integrado', 'web' => 'Web lista'],
            ExecutionStage::query()->orderBy('etapa_id')->pluck('respuesta', 'etapa_id')->all(),
        );
        $model->assertSent(fn (RequestRecord $record) => $record->messages[0]->getContent() === 'Integra api y web'
            && str_contains((string) $record->systemPrompt?->getContent(), "### api\n\nAPI lista")
            && str_contains((string) $record->systemPrompt?->getContent(), "### web\n\nWeb lista"));
        $integrate = $this->stage('integrar');
        $this->assertTrue($integrate->iniciada_en->gte($this->stage('api')->terminada_en));
        $this->assertTrue($integrate->iniciada_en->gte($this->stage('web')->terminada_en));
    }
    public function test_a_failed_stage_cancels_the_ones_waiting_and_fails_the_plan_once_the_running_ones_end(): void
    {
        Queue::fake();
        $plan = $this->startPlan();

        $this->jobFor('api')->failed();

        $this->assertSame(StageStatus::Failed, $this->stage('api')->estado);
        $this->assertSame(StageStatus::Cancelled, $this->stage('integrar')->estado);
        // La que ya estaba en cola sigue: otro worker puede estar ejecutándola. Mientras tanto el plan no se
        // muestra terminado.
        $this->assertSame(StageStatus::Queued, $this->stage('web')->estado);
        $this->assertSame(PlanStatus::Running, $plan->fresh()->estado);

        $web = $this->stage('web');
        $this->app->make(PlanExecution::class)->begin($web);
        $this->app->make(PlanExecution::class)->complete($web, 'Web lista');

        $this->assertSame(StageStatus::Completed, $this->stage('web')->estado);
        $this->assertSame(PlanStatus::Failed, $plan->fresh()->estado);
    }
    public function test_a_stage_the_agent_could_not_do_fails_with_its_reason_and_the_ones_waiting_do_not_start(): void
    {
        Queue::fake();
        $model = $this->fakeModel(new ToolCallMessage(null, [new ToolCall('no_completada', 'call-1', ['motivo' => 'No tengo con qué escribir el archivo.'.str_repeat('á', 600)])]));
        $plan = $this->startPlan();

        $job = $this->jobFor('api')->withFakeQueueInteractions();
        app()->call([$job, 'handle']);
        $job->assertFailedWith(StageError::class);
        $job->failed($job->job->failedWith);

        $stage = $this->stage('api');
        $this->assertSame([StageStatus::Failed, null], [$stage->estado, $stage->respuesta]);
        $this->assertStringStartsWith('No tengo con qué escribir el archivo.', $stage->error);
        $this->assertSame(StageStatus::Cancelled, $this->stage('integrar')->estado);
        // web sigue en cola: el plan fallará cuando termine.
        $this->assertSame(PlanStatus::Running, $plan->fresh()->estado);
        $model->assertCallCount(1);
    }
    public function test_without_the_ai_key_of_who_asked_for_the_plan_its_stages_fail_without_calling_the_model(): void
    {
        $model = $this->fakeModel(new AssistantMessage('API lista'), new AssistantMessage('Web lista'));
        AiKey::query()->delete();

        $plan = $this->startPlan();

        $this->assertSame(StageStatus::Failed, $this->stage('api')->estado);
        $this->assertSame(StageStatus::Failed, $this->stage('web')->estado);
        $this->assertSame(StageStatus::Cancelled, $this->stage('integrar')->estado);
        $this->assertSame(PlanStatus::Failed, $plan->fresh()->estado);
        $model->assertCallCount(0);
    }
    /** @return array<string, array{string}> */
    public static function suspensions(): array
    {
        return ['usuario suspendido' => ['user'], 'tenant suspendido' => ['tenant']];
    }
    #[DataProvider('suspensions')]
    public function test_the_stages_of_a_suspended_requester_fail_without_calling_the_model(string $suspended): void
    {
        $model = $this->fakeModel(new AssistantMessage('API lista'), new AssistantMessage('Web lista'));
        $refusals = $this->refusalsLogged();
        $owner = $suspended === 'user' ? $this->conversation->user : $this->tenant;

        // Se suspende después de aprobar el plan y antes de que corran sus etapas (la cola de los tests es sync).
        $plan = $this->startPlan(afterApproval: fn () => $owner->forceFill(['estado' => 'suspendido'])->save());

        $this->assertSame(StageStatus::Failed, $this->stage('api')->estado);
        $this->assertSame(StageStatus::Failed, $this->stage('web')->estado);
        $this->assertSame(StageStatus::Cancelled, $this->stage('integrar')->estado);
        $this->assertSame(PlanStatus::Failed, $plan->fresh()->estado);
        $model->assertCallCount(0);
        $this->assertSame(['USUARIO_INACTIVO', 'USUARIO_INACTIVO'], $refusals->getArrayCopy());
    }
    /** Su plan corre y su chat responde: suspenderlo los detiene, sin esperar a que lo intenten. */
    #[DataProvider('suspensions')]
    public function test_suspending_the_requester_cancels_their_running_plans_and_stops_their_chat(string $suspended): void
    {
        // Las etapas quedan en la cola, como si un worker estuviera por tomarlas.
        Queue::fake();
        $plan = $this->startPlan();
        $owner = $suspended === 'user' ? $this->conversation->user : $this->tenant;

        $owner->forceFill(['estado' => 'suspendido'])->save();

        $this->assertSame(PlanStatus::Cancelled, $plan->fresh()->estado);
        $this->assertSame([StageStatus::Cancelled], $plan->stages()->pluck('estado')->unique()->values()->all());
        $this->assertTrue(StopSignal::requested($this->conversation->id));
        $this->assertTrue(StopSignal::requested($plan->id));
    }

    /** Suspendido directo en la base no corre ningún observer: lo cierra el scheduler al minuto siguiente. */
    #[DataProvider('suspensions')]
    public function test_a_suspension_made_in_the_database_is_cut_off_by_the_scheduled_command(string $suspended): void
    {
        Queue::fake();
        $plan = $this->startPlan();
        $session = $this->conversation->user->createToken('Web')->getToken();
        $colleagueSession = User::factory()->create()->createToken('Web')->getToken();
        // Un update masivo no dispara los eventos del modelo: es como hacerlo con SQL.
        ($suspended === 'user' ? User::query()->whereKey($this->conversation->user_id) : Tenant::query()->whereKey($this->tenant->id))
            ->update(['estado' => 'suspendido']);

        $this->artisan('cuentas:cerrar-suspendidas')->assertSuccessful();

        $this->assertSame(PlanStatus::Cancelled, $plan->fresh()->estado);
        $this->assertTrue(StopSignal::requested($this->conversation->id));
        $this->assertTrue($session->fresh()->revoked);
        $this->assertSame($suspended === 'tenant', $colleagueSession->fresh()->revoked);
    }

    /**
     * El chat o la aprobación pasó el control de la API justo antes de la suspensión: el turno vuelve a
     * mirar la base al empezar, sin llamar al modelo y sin dejar la conversación tomada.
     */
    #[DataProvider('suspensions')]
    public function test_a_turn_that_starts_just_after_the_requester_was_suspended_does_not_run(string $suspended): void
    {
        $model = $this->fakeModel(new AssistantMessage('Hola'));
        // Sin observers, como si la suspensión llegara entre el control y el turno.
        ($suspended === 'user' ? User::query()->whereKey($this->conversation->user_id) : Tenant::query()->whereKey($this->tenant->id))
            ->update(['estado' => 'suspendido']);

        foreach ([fn ($turn) => $turn->stream($this->conversation, 'Hola'), fn ($turn) => $turn->decide($this->conversation, [])] as $start) {
            try {
                $start(app(ConversationTurn::class));
                $this->fail('El turno empezó');
            } catch (AccountSuspended) {
            }
        }

        $model->assertCallCount(0);
        $this->assertTrue(ConversationTurn::lock($this->conversation, 1)->get());
    }

    /** Toda la empresa de una vez; un plan que falla al cancelarse no deja a los demás corriendo. */
    public function test_suspending_a_company_cuts_everyone_off_even_if_one_plan_fails_to_cancel(): void
    {
        Queue::fake();
        Exceptions::fake();
        $first = $this->startPlan();
        $this->conversation = Conversation::factory()->for($this->conversation->user)->create();
        User::factory()->create();
        $second = $this->startPlan();
        $sessions = User::query()->get()->map(fn (User $user) => $user->createToken('Web')->getToken());
        // La base falla una vez al cancelar el primero: su transacción se deshace y sigue corriendo.
        $failures = 1;
        DB::listen(function (QueryExecuted $query) use (&$failures, $first) {
            if ($failures > 0 && str_starts_with($query->sql, 'update "planes_ejecucion"') && in_array($first->id, $query->bindings, true)) {
                $failures--;
                throw new RuntimeException('La base se cayó');
            }
        });

        $this->tenant->forceFill(['estado' => 'suspendido'])->save();

        $this->assertSame([PlanStatus::Running, PlanStatus::Cancelled], [$first->fresh()->estado, $second->fresh()->estado]);
        Exceptions::assertReported(RuntimeException::class);
        $this->assertSame([true], $sessions->map(fn ($session) => $session->fresh()->revoked)->unique()->values()->all());

        $this->artisan('cuentas:cerrar-suspendidas')->assertSuccessful();
        $this->assertSame([PlanStatus::Cancelled, PlanStatus::Cancelled], [$first->fresh()->estado, $second->fresh()->estado]);
    }

    /** @return array<string, array{Closure(): void}> lo que se le quita a luis después de aprobar el plan */
    public static function revocations(): array
    {
        $permission = fn (string $name) => fn () => Permission::query()->where('name', $name)->sole()->roles()->detach();

        return [
            'el agente' => [fn () => Agent::query()->where('slug', 'coder')->sole()->roles()->detach()],
            'la lectura' => [$permission('repository.read')],
            'la escritura' => [$permission('repository.write')],
        ];
    }
    /** El modelo solo iba a responder con texto: ninguna herramienta lo habría notado. */
    #[DataProvider('revocations')]
    public function test_the_stages_of_a_requester_who_lost_a_permission_fail_without_calling_the_model(Closure $revoke): void
    {
        $model = $this->fakeModel(new AssistantMessage('API lista'), new AssistantMessage('Web lista'));
        $refusals = $this->refusalsLogged();
        // Después de aprobar el plan y antes de que corran sus etapas (la cola de los tests es sync).
        $plan = $this->startPlan(afterApproval: $revoke);

        $this->assertSame([StageStatus::Failed, StageError::permissionRevoked()->getMessage()], [$this->stage('api')->estado, $this->stage('api')->error]);
        $this->assertSame(StageError::permissionRevoked()->getMessage(), $this->stage('web')->error);
        $this->assertSame(StageStatus::Cancelled, $this->stage('integrar')->estado);
        $this->assertSame(PlanStatus::Failed, $plan->fresh()->estado);
        $model->assertCallCount(0);
        $this->assertSame(['PERMISO_REVOCADO', 'PERMISO_REVOCADO'], $refusals->getArrayCopy());
    }
    /** Una etapa de horas: la cola la entregó muchas veces mientras corría, y una entrega más la termina. */
    public function test_a_stage_has_no_time_limit_and_its_repeated_deliveries_do_not_make_it_fail(): void
    {
        config(['queue.default' => 'database']);
        $this->fakeModel(new AssistantMessage('API lista'));
        $this->startPlan();
        $api = DB::connection('pgsql')->table('jobs')->orderBy('id')->first();
        DB::connection('pgsql')->table('jobs')->where('id', $api->id)->update(['attempts' => 50]);

        $this->artisan('queue:work', ['connection' => 'database', '--once' => true])->assertSuccessful();

        // La otra etapa queda en la cola, que es central: la tomaría otro test.
        $this->artisan('queue:clear', ['connection' => 'database', '--force' => true]);
        $this->assertSame(0, json_decode($api->payload, true)['timeout']);
        $this->assertSame([StageStatus::Completed, 1], [$this->stage('api')->estado, $this->stage('api')->intentos]);
    }
    /** Con `auto`, Horizon mata a los workers que sobran aunque estén ocupados; con `simple` no sobra ninguno. */
    public function test_horizon_does_not_kill_busy_workers(): void
    {
        $this->assertSame('simple', config('horizon.defaults.supervisor-1.balance'));
        // Horizon pide que sea menor; si no, la cola repite trabajos que todavía corren.
        $this->assertLessThan(config('queue.connections.redis.retry_after'), config('horizon.defaults.supervisor-1.timeout'));
    }
    /** Su worker murió en cada intento, sin lanzar ningún error que la cola pueda contar. */
    public function test_a_stage_that_keeps_killing_its_worker_stops_being_retried(): void
    {
        Queue::fake();
        $model = $this->fakeModel(new AssistantMessage('API lista'));
        $this->startPlan();
        $this->stage('api')->forceFill(['estado' => StageStatus::Running, 'intentos' => 10])->save();

        $job = $this->jobFor('api')->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        $job->assertFailed();
        $model->assertCallCount(0);
    }
    /**
     * Su worker murió una vez (sin error que la cola cuente) y otro intento falló: el tercero que falla es
     * el último, aunque para la cola sea su segunda excepción. La etapa no queda en curso sin worker.
     */
    public function test_the_third_failed_attempt_fails_the_stage_even_if_an_earlier_one_ended_without_an_error(): void
    {
        Queue::fake();
        // Sin respuestas, el proveedor falso falla como un proveedor caído.
        $this->fakeModel();
        $this->startPlan();
        $this->stage('api')->forceFill(['estado' => StageStatus::Running, 'intentos' => 2])->save();

        $job = $this->jobFor('api')->withFakeQueueInteractions();
        app()->call([$job, 'handle']);
        $job->assertFailedWith(ProviderException::class);
        $job->failed($job->job->failedWith);

        $this->assertSame([StageStatus::Failed, 3], [$this->stage('api')->estado, $this->stage('api')->intentos]);
        $job->assertNotReleased();
        // No se va a retomar: no queda nada guardado para eso.
        $this->assertSame(0, AgentRun::query()->count());
    }
    /** Interrumpieron el plan mientras la etapa esperaba su reintento: su entrega no deja nada guardado. */
    public function test_a_stage_cancelled_while_waiting_for_its_retry_leaves_nothing_saved_to_resume_it(): void
    {
        Queue::fake();
        // Sin respuestas, el proveedor falso falla como un proveedor caído.
        $this->fakeModel();
        $plan = $this->startPlan();
        try {
            app()->call([$this->jobFor('api')->withFakeQueueInteractions(), 'handle']);
            $this->fail('La etapa debía fallar.');
        } catch (ProviderException) {
        }
        $this->assertSame([StageStatus::Retrying, true], [$this->stage('api')->estado, AgentRun::query()->exists()]);
        app(PlanExecution::class)->cancel($plan);

        $this->runStage('api');

        $this->assertSame(StageStatus::Cancelled, $this->stage('api')->estado);
        $this->assertSame(0, AgentRun::query()->count());
    }
    /** El worker guardó la etapa como completada y murió antes de soltar el resultado: la entrega repetida lo suelta. */
    public function test_a_repeated_delivery_of_a_completed_stage_releases_the_result_its_worker_did_not(): void
    {
        Queue::fake();
        $model = $this->fakeModel(new AssistantMessage('API lista'));
        $this->startPlan();
        app(StageAgent::class)->forStage($this->stage('api'))->run(ExecutionRequest::start(
            new AgentStartEvent([new UserMessage('Expón el endpoint')]),
            runId: $this->stage('api')->id,
        ));
        $this->stage('api')->forceFill(['estado' => StageStatus::Completed, 'respuesta' => 'API lista'])->save();

        $this->runStage('api');

        $model->assertCallCount(1);
        $this->assertSame(0, AgentRun::query()->count());
    }
    /** Borran la conversación mientras su etapa llama al modelo: el job termina sin error. */
    public function test_deleting_the_conversation_while_its_stage_runs_ends_the_job_without_an_error(): void
    {
        Queue::fake();
        $this->startPlan();
        $conversation = $this->conversation;
        $this->fakeProviders(fn () => new class($conversation) extends FakeAIProvider
        {
            public function __construct(private Conversation $conversation)
            {
                parent::__construct();
            }

            public function stream(Message ...$messages): \Generator
            {
                $this->conversation->delete();
                throw HttpException::networkError(HttpRequest::post('http://modelo'), 'cortado');
                yield;
            }
        });

        $this->runStage('api');

        $this->assertSame([0, 0], [ExecutionStage::query()->count(), AgentRun::query()->count()]);
    }
    public function test_a_stage_in_its_last_attempt_is_not_failed_while_another_worker_runs_it(): void
    {
        Queue::fake();
        $model = $this->fakeModel(new AssistantMessage('API lista'));
        $this->startPlan();
        $this->stage('api')->forceFill(['estado' => StageStatus::Running, 'intentos' => 10])->save();
        $agent = app(StageAgent::class)->forStage($this->stage('api'));
        $start = new AgentStartEvent([new UserMessage('Expón el endpoint')]);
        $start->options->stream = true;
        $running = $agent->events(ExecutionRequest::start($start, runId: $this->stage('api')->id));
        // Otro worker ya la empezó y va por el primer trozo de la respuesta.
        $running->current();

        $job = $this->jobFor('api')->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        $job->assertNotFailed();
        $job->assertReleased();
        $this->assertSame([StageStatus::Running, 10], [$this->stage('api')->estado, $this->stage('api')->intentos]);
    }
    public function test_a_retry_continues_the_same_run_of_the_stage_instead_of_starting_another(): void
    {
        Queue::fake();
        // Sin respuestas, el proveedor falso falla como un proveedor caído a mitad de la etapa.
        $model = $this->fakeModel();
        $this->startPlan();

        try {
            $this->runStage('api');
            $this->fail('La etapa debía fallar.');
        } catch (ProviderException) {
        }
        $this->assertSame(StageStatus::Running, $this->stage('api')->estado);

        $model->addResponses(new AssistantMessage('API lista'));
        $this->runStage('api');

        $this->assertSame(StageStatus::Completed, $this->stage('api')->estado);
        // El mensaje de la tarea no se repite en el hilo: es la misma ejecución, retomada.
        $this->assertSame(['user', 'assistant'], AgentMessage::query()->where('thread_id', $this->stage('api')->id)->orderBy('id')->pluck('role')->all());
    }
    public function test_a_worker_that_dies_after_the_agent_answered_does_not_call_the_model_again(): void
    {
        Queue::fake();
        $model = $this->fakeModel(new AssistantMessage('API lista'));
        $this->startPlan();
        // El agente responde, pero el worker muere antes de guardar la etapa como completada.
        app(StageAgent::class)->forStage($this->stage('api'))->run(ExecutionRequest::start(
            new AgentStartEvent([new UserMessage('Expón el endpoint')]),
            runId: $this->stage('api')->id,
        ));

        $this->runStage('api');

        $model->assertCallCount(1);
        $this->assertSame([StageStatus::Completed, 'API lista'], [$this->stage('api')->estado, $this->stage('api')->respuesta]);
        $this->assertSame(0, AgentRun::query()->count());
    }
    /** La cola vuelve a entregar la etapa mientras su worker guarda el resultado: los dos intentan cerrarla. */
    public function test_two_deliveries_that_close_the_same_stage_do_not_conflict(): void
    {
        Queue::fake();
        $model = $this->fakeModel(new AssistantMessage('API lista'));
        $this->startPlan();
        $first = app(StageAgent::class)->forStage($this->stage('api'));
        $first->run(ExecutionRequest::start(new AgentStartEvent([new UserMessage('Expón el endpoint')]), runId: $this->stage('api')->id));
        // Justo después de que la segunda la guarda, la primera la cierra.
        $closed = false;
        DB::listen(function (QueryExecuted $query) use ($first, &$closed) {
            if (! $closed && str_starts_with($query->sql, 'update "etapas_ejecucion"') && in_array(StageStatus::Completed->value, $query->bindings, true)) {
                $closed = true;
                $first->acknowledge($this->stage('api')->id);
            }
        });

        $this->runStage('api');

        $this->assertTrue($closed);
        $model->assertCallCount(1);
        $this->assertSame([StageStatus::Completed, 'API lista'], [$this->stage('api')->estado, $this->stage('api')->respuesta]);
        $this->assertSame(0, AgentRun::query()->count());
    }
    /** Quien pidió el plan quita su clave a mitad: la entrega repetida no hace fallar lo que sigue corriendo. */
    public function test_a_repeated_delivery_does_not_fail_a_running_stage_whose_key_was_removed(): void
    {
        Queue::fake();
        $this->fakeModel(new AssistantMessage('API lista'));
        $this->startPlan();
        $this->stage('api')->forceFill(['estado' => StageStatus::Running, 'intentos' => 1])->save();
        $start = new AgentStartEvent([new UserMessage('Expón el endpoint')]);
        $start->options->stream = true;
        $running = app(StageAgent::class)->forStage($this->stage('api'))->events(ExecutionRequest::start($start, runId: $this->stage('api')->id));
        $running->current();
        AiKey::query()->delete();

        $job = $this->jobFor('api')->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        $job->assertNotFailed();
        $job->assertReleased();
        $this->assertSame([StageStatus::Running, 1], [$this->stage('api')->estado, $this->stage('api')->intentos]);
    }
    public function test_a_repeated_delivery_of_a_finished_stage_does_nothing(): void
    {
        Queue::fake();
        $model = $this->fakeModel(new AssistantMessage('API lista'));
        $this->startPlan();
        $this->runStage('api');

        $this->runStage('api');

        $model->assertCallCount(1);
        $this->assertSame('API lista', $this->stage('api')->respuesta);
    }
    public function test_a_cancelled_plan_keeps_what_finished_and_starts_nothing_else(): void
    {
        Queue::fake();
        $model = $this->fakeModel(new AssistantMessage('API lista'));
        $plan = $this->startPlan();
        $this->runStage('api');

        app(PlanExecution::class)->cancel($plan);
        $this->runStage('web');

        $this->assertSame(PlanStatus::Cancelled, $plan->fresh()->estado);
        $this->assertSame(
            ['api' => StageStatus::Completed, 'integrar' => StageStatus::Cancelled, 'web' => StageStatus::Cancelled],
            ExecutionStage::query()->orderBy('etapa_id')->pluck('estado', 'etapa_id')->all(),
        );
        $this->assertSame(['api', 'web'], $this->queuedStages());
        $model->assertCallCount(1);
    }
    public function test_a_stage_cancelled_just_before_it_begins_does_not_count_an_attempt(): void
    {
        Queue::fake();
        $plan = $this->startPlan();
        $readBefore = $this->stage('api');
        app(PlanExecution::class)->cancel($plan);

        $began = app(PlanExecution::class)->begin($readBefore);

        $this->assertFalse($began);
        $this->assertSame([StageStatus::Cancelled, 0], [$this->stage('api')->estado, $this->stage('api')->intentos]);
    }
    /** @return array<string, array{string}> */
    public static function lateResults(): array
    {
        return ['completes' => ['complete'], 'fails' => ['fail'], 'retries' => ['retrying']];
    }
    #[DataProvider('lateResults')]
    public function test_a_late_result_does_not_change_a_cancelled_plan(string $result): void
    {
        Queue::fake();
        $plan = $this->startPlan();
        $execution = app(PlanExecution::class);
        $execution->begin($this->stage('api'));
        $execution->cancel($plan);
        $events = StageEvent::query()->count();

        match ($result) {
            'complete' => $execution->complete($this->stage('api'), 'Tarde'),
            'fail' => $execution->fail($this->stage('api'), 'Tarde'),
            'retrying' => $execution->retrying($this->stage('api'), 10, 3),
        };

        $this->assertSame([PlanStatus::Cancelled, StageStatus::Cancelled], [$plan->fresh()->estado, $this->stage('api')->estado]);
        $this->assertSame([null, null], [$this->stage('api')->respuesta, $this->stage('api')->error]);
        $this->assertSame($events, StageEvent::query()->count());
        $this->assertSame(['api', 'web'], $this->queuedStages());
    }
    public function test_interrupting_a_plan_cuts_the_model_call_of_its_running_stage_without_failing_or_retrying(): void
    {
        Queue::fake();
        $plan = $this->startPlan();
        // El plan se interrumpe mientras el proveedor todavía no contesta: la llamada se corta.
        $calls = 0;
        $this->fakeProviders(function () use ($plan, &$calls) {
            return new class($plan, $calls) extends FakeAIProvider
            {
                public function __construct(private ExecutionPlan $plan, private int &$calls)
                {
                    parent::__construct();
                }

                public function stream(Message ...$messages): \Generator
                {
                    $this->calls++;
                    app(PlanExecution::class)->cancel($this->plan);
                    throw HttpException::networkError(HttpRequest::post('http://modelo'), 'cortado');
                    yield;
                }
            };
        });
        AiKey::forceCreate(['user_id' => $this->conversation->user_id, 'proveedor' => 'anthropic', 'etiqueta' => 'Respaldo', 'clave' => 'otra-clave-0000000000']);

        $this->runStage('api');

        // No se probó la clave de respaldo, y la etapa no quedó fallida ni esperando un reintento.
        $this->assertSame(1, $calls);
        $this->assertSame([StageStatus::Cancelled, 1, null], [$this->stage('api')->estado, $this->stage('api')->intentos, $this->stage('api')->error]);
        $this->assertSame(PlanStatus::Cancelled, $plan->fresh()->estado);
        // No queda nada guardado para retomarla.
        $this->assertSame(0, AgentRun::query()->count());
    }
    /** El modelo alcanza a responder entero justo cuando interrumpen: la etapa no se completa ni empieza otra. */
    public function test_an_answer_that_arrives_after_the_interruption_is_discarded(): void
    {
        Queue::fake();
        $plan = $this->startPlan();
        $this->fakeProviders(fn () => new class($plan) extends FakeAIProvider
        {
            public function __construct(private ExecutionPlan $plan)
            {
                parent::__construct(new AssistantMessage('Respuesta tardía'));
            }

            public function stream(Message ...$messages): \Generator
            {
                $answer = yield from parent::stream(...$messages);
                app(PlanExecution::class)->cancel($this->plan);

                return $answer;
            }
        });

        $this->runStage('api');

        $this->assertSame([PlanStatus::Cancelled, StageStatus::Cancelled], [$plan->fresh()->estado, $this->stage('api')->estado]);
        $this->assertSame([null, null], [$this->stage('api')->respuesta, $this->stage('api')->error]);
        $this->assertSame(['api', 'web'], $this->queuedStages());
        $this->assertSame(0, AgentRun::query()->count());
    }
    public function test_a_stage_waiting_for_its_retry_does_nothing_after_the_interruption(): void
    {
        Queue::fake();
        $model = $this->fakeModel(new AssistantMessage('no debería llegar'));
        $plan = $this->startPlan();
        $execution = app(PlanExecution::class);
        $execution->begin($this->stage('api'));
        $execution->retrying($this->stage('api'), 10, 3);

        $execution->cancel($plan);
        // La cola entrega el reintento que ya estaba programado.
        $this->runStage('api');

        $model->assertNothingSent();
        $this->assertSame([StageStatus::Cancelled, 1, null], [$this->stage('api')->estado, $this->stage('api')->intentos, $this->stage('api')->proximo_reintento_en]);
    }
    public function test_cancelling_a_plan_does_not_touch_another_one(): void
    {
        Queue::fake();
        $cancelled = $this->startPlan();
        $this->conversation = Conversation::factory()->for($this->conversation->user)->create();
        $other = $this->startPlan();

        app(PlanExecution::class)->cancel($cancelled);

        $this->assertSame(PlanStatus::Running, $other->fresh()->estado);
        $this->assertSame([StageStatus::Queued, StageStatus::Pending, StageStatus::Queued], $other->stages()->orderBy('etapa_id')->pluck('estado')->all());
    }
    public function test_stages_and_their_history_stay_in_the_tenant_and_go_with_the_conversation(): void
    {
        $this->fakeModel(new AssistantMessage('API lista'), new AssistantMessage('Web lista'), new AssistantMessage('Integrado'));
        $this->startPlan();
        $threads = ExecutionStage::query()->pluck('id')->all();

        $this->assertSame([3, 6], [ExecutionStage::query()->count(), AgentMessage::query()->whereIn('thread_id', $threads)->count()]);
        $this->assertSame([0, 0], Tenant::query()->findOrFail('otro-tenant')->run(fn () => [ExecutionStage::query()->count(), AgentMessage::query()->count()]));

        $this->conversation->delete();

        $this->assertSame(0, ExecutionStage::query()->count());
        $this->assertSame(0, AgentMessage::query()->whereIn('thread_id', $threads)->count());
    }
    /** @param  (Closure(): void)|null  $afterApproval  lo que cambia entre aprobar el plan y que corran sus etapas */
    private function startPlan(?Closure $afterApproval = null): ExecutionPlan
    {
        $plan = ['pipelineId' => 'web-api', 'stages' => [
            ['id' => 'api', 'prompt' => 'Expón el endpoint', 'agent' => 'coder', 'repository' => 'api', 'dependsOn' => [], 'paths' => ['src/']],
            ['id' => 'web', 'prompt' => 'Agrega el formulario', 'agent' => 'coder', 'repository' => 'web', 'dependsOn' => [], 'paths' => ['src/']],
            ['id' => 'integrar', 'prompt' => 'Integra api y web', 'agent' => 'coder', 'repository' => 'web', 'dependsOn' => ['api', 'web'], 'paths' => ['src/']],
        ]];
        $context = RunContext::for($this->conversation);
        $validation = app(PlanValidator::class)->validate($plan, app(UserCatalog::class)->for($context->userId));
        $record = app(PlanRegistry::class)->register($plan, $validation, $context);
        if ($afterApproval !== null) {
            $afterApproval();
        }
        app(PlanExecution::class)->start($record);

        return $record;
    }
    /** @return ArrayObject<int, string> el resultado de cada etapa rechazada al empezar, según se registra */
    private function refusalsLogged(): ArrayObject
    {
        $refusals = new ArrayObject;
        Log::listen(function (MessageLogged $log) use ($refusals) {
            if ($log->message === 'Etapa rechazada al empezar') {
                $refusals[] = $log->context['resultado'];
            }
        });

        return $refusals;
    }
    /** @return list<string> las etapas encoladas, en el orden en que se encolaron */
    private function queuedStages(): array
    {
        $ids = Queue::pushed(RunStageJob::class)->map(fn (RunStageJob $job) => $job->stageId)->all();

        return array_map(fn (string $id) => ExecutionStage::query()->findOrFail($id)->etapa_id, $ids);
    }
    /** Lo que hace un worker con el job de la etapa. */
    private function runStage(string $stageId): void
    {
        app()->call([$this->jobFor($stageId), 'handle']);
    }
    private function jobFor(string $stageId): RunStageJob
    {
        return new RunStageJob($this->stage($stageId)->id);
    }
    private function stage(string $stageId): ExecutionStage
    {
        return ExecutionStage::query()->where('etapa_id', $stageId)->firstOrFail();
    }
}
