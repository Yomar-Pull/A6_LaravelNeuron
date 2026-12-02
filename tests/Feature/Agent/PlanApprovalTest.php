<?php

namespace Tests\Feature\Agent;

use App\Enums\PlanStatus;
use App\Enums\StageStatus;
use App\Jobs\RunStageJob;
use App\Models\AgentRun;
use App\Models\Conversation;
use App\Models\ExecutionPlan;
use App\Models\Repository;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserPermission;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Testing\RequestRecord;
use NeuronAI\Tools\ToolCall;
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
    use RefreshDatabase;
    private Tenant $tenant;
    private User $luis;
    private Conversation $conversation;
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->tenant = Tenant::query()->where('slug', 'yomar')->firstOrFail();
        $this->luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->giveAiKey($this->luis);
        $this->conversation = Conversation::factory()->for($this->tenant)->for($this->luis)->create();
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

        $this->send('Actualiza la web')
            ->assertOk()
            ->assertJsonPath('aprobacionesPendientes.0.id', 'call-1')
            ->assertJsonPath('aprobacionesPendientes.0.herramienta', 'registrar_plan')
            ->assertJsonPath('aprobacionesPendientes.0.argumentos', $this->plan());

        // En pausa: nada registrado todavía, y la pausa vive en la base, no en el proceso.
        $this->assertSame(0, ExecutionPlan::withoutTenantScope()->count());
        $this->assertSame([$this->tenant->id], AgentRun::withoutTenantScope()->pluck('tenant_id')->unique()->values()->all());
        $model->assertCallCount(1);

        $this->decide(['id' => 'call-1', 'decision' => 'aprobar'])
            ->assertOk()
            ->assertJsonPath('respuesta', 'Listo, el plan quedó registrado.')
            ->assertJsonPath('aprobacionesPendientes', []);

        $plan = ExecutionPlan::withoutTenantScope()->sole();
        $this->assertSame(['web-1', $this->conversation->id, $this->tenant->id], [$plan->pipeline_id, $plan->conversacion_id, $plan->tenant_id]);
        $this->assertStringContainsString('"registrado":true', $this->toolResultSentTo($model));
        $this->assertSame([StageStatus::Completed], $plan->stages()->pluck('estado')->all());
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
        $this->send('Actualiza la web')->assertOk();
        $this->decide(['id' => 'call-1', 'decision' => 'aprobar'])->assertOk();

        $this->send('Mientras tanto, expón el endpoint en la api')->assertOk()->assertJsonPath('aprobacionesPendientes.0.id', 'call-2');
        $this->decide(['id' => 'call-2', 'decision' => 'aprobar'])->assertOk()->assertJsonPath('respuesta', 'Plan B en marcha.');

        $this->assertSame(
            ['api-1' => PlanStatus::Running, 'web-1' => PlanStatus::Running],
            ExecutionPlan::withoutTenantScope()->orderBy('pipeline_id')->pluck('estado', 'pipeline_id')->all(),
        );
        Queue::assertPushed(RunStageJob::class, 2);
    }
    public function test_the_conversation_shows_its_plans_with_the_progress_of_each_stage(): void
    {
        $this->fakeModel($this->proposes($this->plan()), new AssistantMessage('Formulario actualizado.'), new AssistantMessage('Listo.'));
        $this->send('Actualiza la web')->assertOk();
        $this->decide(['id' => 'call-1', 'decision' => 'aprobar'])->assertOk();

        $this->getJson("/api/v1/tenants/yomar/conversaciones/{$this->conversation->id}/planes")
            ->assertOk()
            ->assertJsonPath('data.0.pipelineId', 'web-1')
            ->assertJsonPath('data.0.estado', 'completado')
            ->assertJsonPath('data.0.etapas.0.id', 'web')
            ->assertJsonPath('data.0.etapas.0.estado', 'completada')
            ->assertJsonPath('data.0.etapas.0.respuesta', 'Formulario actualizado.');

        $other = User::factory()->for($this->tenant)->create();
        Passport::actingAs($other);
        $this->getJson("/api/v1/tenants/yomar/conversaciones/{$this->conversation->id}/planes")->assertNotFound();
    }
    public function test_a_rejected_plan_is_not_registered_and_the_model_receives_the_reason(): void
    {
        $model = $this->fakeModel($this->proposes($this->plan()), new AssistantMessage('Entendido, lo replanteo.'));
        $this->send('Actualiza la web')->assertOk();

        $this->decide(['id' => 'call-1', 'decision' => 'rechazar', 'motivo' => 'Primero revisa la API'])
            ->assertOk()
            ->assertJsonPath('respuesta', 'Entendido, lo replanteo.');

        $this->assertSame(0, ExecutionPlan::withoutTenantScope()->count());
        $this->assertStringContainsString('Primero revisa la API', $this->toolResultSentTo($model));
    }
    public function test_an_invalid_plan_goes_back_to_the_model_without_asking_the_user(): void
    {
        $plan = $this->plan(agent: 'revisor');
        $model = $this->fakeModel($this->proposes($plan), new AssistantMessage('No tienes el agente revisor.'));

        $this->send('Revisa la web')
            ->assertOk()
            ->assertJsonPath('respuesta', 'No tienes el agente revisor.')
            ->assertJsonPath('aprobacionesPendientes', []);

        $this->assertSame(0, ExecutionPlan::withoutTenantScope()->count());
        $this->assertStringContainsString('PERMISOS_PLAN_RECHAZADOS', $this->toolResultSentTo($model));
    }
    public function test_a_permission_revoked_while_waiting_makes_the_approved_plan_fail(): void
    {
        $model = $this->fakeModel($this->proposes($this->plan()), new AssistantMessage('Ya no tienes acceso a web.'));
        $this->send('Actualiza la web')->assertOk()->assertJsonCount(1, 'aprobacionesPendientes');

        app(TenantContext::class)->set($this->tenant);
        UserPermission::query()->where('user_id', $this->luis->id)
            ->where('repositorio_id', Repository::query()->where('slug', 'web')->value('id'))
            ->delete();

        $this->decide(['id' => 'call-1', 'decision' => 'aprobar'])->assertOk();

        $this->assertSame(0, ExecutionPlan::withoutTenantScope()->count());
        $this->assertStringContainsString('DESTINO_NO_AUTORIZADO', $this->toolResultSentTo($model));
    }
    public function test_a_new_message_while_a_plan_waits_is_rejected(): void
    {
        $model = $this->fakeModel($this->proposes($this->plan()), new AssistantMessage('no debería llegar'));
        $this->send('Actualiza la web')->assertOk();

        $this->send('¿Y ahora?')
            ->assertConflict()
            ->assertJsonPath('message', 'La conversación espera que apruebes o rechaces el plan propuesto.');

        $model->assertCallCount(1);
    }
    public function test_a_decision_without_anything_pending_is_rejected(): void
    {
        $this->fakeModel(new AssistantMessage('Hola'));
        $this->send('Hola')->assertOk();

        $this->decide(['id' => 'call-1', 'decision' => 'aprobar'])
            ->assertConflict()
            ->assertJsonPath('message', 'La conversación no tiene ninguna aprobación pendiente.');
    }
    public function test_a_decision_for_something_that_is_not_pending_is_invalid(): void
    {
        $this->fakeModel($this->proposes($this->plan()));
        $this->send('Actualiza la web')->assertOk();

        $this->decide(['id' => 'otra', 'decision' => 'aprobar'])->assertUnprocessable()->assertJsonValidationErrors('decisiones');
        $this->decide(['id' => 'call-1', 'decision' => 'quizas'])->assertUnprocessable()->assertJsonValidationErrors('decisiones.0.decision');
    }
    public function test_the_model_only_sees_the_agents_and_repositories_of_the_user(): void
    {
        $model = $this->fakeModel(new AssistantMessage('Hola'));

        $this->send('Hola')->assertOk();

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

        $this->send('Borra la web')
            ->assertOk()
            ->assertJsonPath('respuesta', 'Esa herramienta no existe; no puedo borrar repositorios.');

        $this->assertStringContainsString('borrar_repositorio is not registered', $this->toolResultSentTo($model));
    }
    public function test_an_internal_failure_of_the_tool_is_reported_and_the_model_gets_no_details(): void
    {
        Exceptions::fake();
        $model = $this->fakeModel($this->proposes($this->plan()), new AssistantMessage('No pude registrar el plan.'));
        $this->send('Actualiza la web')->assertOk();
        // La base falla justo al registrar el plan aprobado.
        Schema::drop('planes_ejecucion');

        $this->decide(['id' => 'call-1', 'decision' => 'aprobar'])
            ->assertOk()
            ->assertJsonPath('respuesta', 'No pude registrar el plan.');

        $result = $this->toolResultSentTo($model);
        $this->assertStringContainsString('falló por un error interno', $result);
        $this->assertStringNotContainsString('planes_ejecucion', $result);
        Exceptions::assertReported(QueryException::class);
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
    private function send(string $message): TestResponse
    {
        return $this->postJson("/api/v1/tenants/yomar/conversaciones/{$this->conversation->id}/mensajes", ['mensaje' => $message]);
    }
    /** @param  array<string, mixed>  ...$decisions */
    private function decide(array ...$decisions): TestResponse
    {
        return $this->postJson("/api/v1/tenants/yomar/conversaciones/{$this->conversation->id}/aprobaciones", ['decisiones' => $decisions]);
    }
}
