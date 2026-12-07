<?php

namespace Tests\Feature\Plans;

use App\Enums\PlanStatus;
use App\Jobs\RunStageJob;
use App\Models\AgentMessage;
use App\Models\AgentRun;
use App\Models\Conversation;
use App\Models\ExecutionPlan;
use App\Models\ExecutionStage;
use App\Models\User;
use App\Neuron\Agents\StageAgent;
use App\Neuron\ConversationTurn;
use App\Neuron\RunContext;
use App\Neuron\StopSignal;
use App\Permissions\UserCatalog;
use App\Plans\PlanExecution;
use App\Plans\PlanRegistry;
use App\Plans\PlanValidator;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use NeuronAI\Agent\Events\AgentStartEvent;
use NeuronAI\Chat\History\EloquentMessageStore;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Workflow\Executor\ExecutionRequest;
use RuntimeException;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Borrar una conversación que está trabajando: primero se detiene todo y después se borra, así nadie
 * escribe en ella después. Si algo no se detiene a tiempo, no se borra nada.
 */
class DeleteWorkingConversationTest extends TestCase
{
    use InteractsWithTenants;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndEnterYomar();
        $luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->giveAiKey($luis);
        $this->conversation = Conversation::factory()->for($luis)->create();
        Passport::actingAs($luis);
        // La espera no tarda de verdad.
        Sleep::fake(syncWithCarbon: true);
    }

    public function test_a_reply_in_progress_is_stopped_and_then_the_conversation_is_deleted(): void
    {
        $reply = ConversationTurn::lock($this->conversation, 60);
        $reply->get();
        // La respuesta termina cuando ve el pedido de detenerse.
        Sleep::whenFakingSleep(function () use ($reply) {
            if (StopSignal::requested($this->conversation->id)) {
                $reply->release();
            }
        });

        $this->deleteConversation()->assertNoContent();

        $this->assertTrue(StopSignal::requested($this->conversation->id));
        $this->assertModelMissing($this->conversation);
    }

    public function test_a_reply_that_does_not_stop_keeps_the_conversation(): void
    {
        ConversationTurn::lock($this->conversation, 60)->get();

        $this->deleteConversation()->assertConflict()->assertJsonPath('error.code', 'CONVERSATION_BUSY');

        $this->assertModelExists($this->conversation);
    }

    public function test_a_running_plan_is_interrupted_and_its_queued_stage_does_nothing_afterwards(): void
    {
        Queue::fake();
        $model = $this->fakeModel(new AssistantMessage('no debería llegar'));
        $stage = $this->startPlan();

        $this->deleteConversation()->assertNoContent();
        app()->call([new RunStageJob($stage->id), 'handle']);

        $model->assertNothingSent();
        $this->assertModelMissing($this->conversation);
        $this->assertSame([0, 0, 0], [ExecutionStage::query()->count(), AgentMessage::query()->count(), AgentRun::query()->count()]);
    }

    public function test_a_stage_that_does_not_stop_keeps_the_conversation_and_its_plan_interrupted(): void
    {
        Queue::fake();
        $this->fakeModel(new AssistantMessage('Trabajando'));
        $stage = $this->startPlan();
        // La etapa está en manos de otro worker.
        $start = new AgentStartEvent([new UserMessage('Expón el endpoint')]);
        $start->options->stream = true;
        $working = app(StageAgent::class)->forStage($stage)->events(ExecutionRequest::start($start, runId: $stage->id));
        $working->current();

        $this->deleteConversation()->assertConflict()->assertJsonPath('error.code', 'CONVERSATION_BUSY');

        $this->assertModelExists($this->conversation);
        $this->assertSame(PlanStatus::Cancelled, ExecutionPlan::query()->sole()->estado);
    }

    public function test_a_deletion_that_fails_halfway_keeps_the_conversation_and_its_history(): void
    {
        (new EloquentMessageStore(AgentMessage::class))->append($this->conversation->id, new UserMessage('Hola'));
        // La base falla después de que el observer borró el historial y de borrar la conversación.
        Conversation::deleted(fn () => throw new RuntimeException('La base dejó de responder.'));

        $this->deleteConversation()->assertServerError();

        $this->assertModelExists($this->conversation);
        $this->assertSame(1, AgentMessage::query()->count());
    }

    private function deleteConversation(): TestResponse
    {
        return $this->deleteJson("/api/conversations/{$this->conversation->id}");
    }

    private function startPlan(): ExecutionStage
    {
        $plan = ['pipelineId' => 'api-1', 'stages' => [
            ['id' => 'api', 'prompt' => 'Expón el endpoint', 'agent' => 'coder', 'repository' => 'api', 'dependsOn' => [], 'paths' => ['src/']],
        ]];
        $context = RunContext::for($this->conversation);
        $validation = app(PlanValidator::class)->validate($plan, app(UserCatalog::class)->for($context->userId));
        app(PlanExecution::class)->start(app(PlanRegistry::class)->register($plan, $validation, $context));

        return ExecutionStage::query()->sole();
    }
}
