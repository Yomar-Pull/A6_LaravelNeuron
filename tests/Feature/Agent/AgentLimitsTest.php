<?php

namespace Tests\Feature\Agent;

use App\Enums\StageStatus;
use App\Models\Agent;
use App\Models\AgentMessage;
use App\Models\Conversation;
use App\Models\ExecutionStage;
use App\Models\Permission;
use App\Models\PlanProposal;
use App\Models\Repository;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Agent\AgentLimitReached;
use App\Services\Agent\ConversationTurn;
use App\Services\Agent\RunContext;
use App\Services\Plans\PermissionCatalog;
use App\Services\Plans\PlanCatalog;
use App\Services\Plans\PlanExecution;
use App\Services\Plans\PlanRegistry;
use App\Services\Plans\PlanValidator;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Laravel\Passport\Passport;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Tools\ToolCall;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\InteractsWithTenants;
use Tests\Concerns\ReadsServerEvents;
use Tests\TestCase;

/** T08: el agente corrige lo que se le rechaza, pero no para siempre; lo no permitido se corta antes. */
class AgentLimitsTest extends TestCase
{
    use InteractsWithTenants, ReadsServerEvents;

    private Tenant $tenant;

    private Conversation $conversation;

    private string $root;

    private int $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->seedAndEnterYomar();
        $luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->giveAiKey($luis);
        $this->conversation = Conversation::factory()->for($luis)->create();
        Passport::actingAs($luis);
        $this->root = sys_get_temp_dir().'/a6-limites-'.bin2hex(random_bytes(4));
        File::makeDirectory("{$this->root}/src", recursive: true);
        Process::path($this->root)->run(['git', 'init', '-q'])->throw();
        Repository::query()->where('slug', 'api')->update(['ruta_raiz' => $this->root]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_a_rejected_plan_is_corrected_and_waits_for_approval(): void
    {
        $this->fakeModel($this->plan('ajeno'), $this->plan('api'));

        $events = $this->chat('Hazlo');

        $this->assertSame(['plan', 'done'], array_column(array_slice($events, -2), 0));
        $this->assertSame('api', PlanProposal::query()->sole()->plan['stages'][0]['repository']);
    }

    public function test_asking_twice_for_a_repository_the_user_does_not_have_stops_the_chat(): void
    {
        $model = $this->fakeModel($this->plan('ajeno'), $this->plan('ajeno'), new AssistantMessage('no debería llegar'));

        $events = $this->chat('Hazlo');

        $this->assertSame(['error', ['code' => 'AGENT_NOT_AUTHORIZED', 'message' => 'Se detuvo al agente: pidió 2 veces algo que no está permitido.', 'conversationId' => $this->conversation->id]], end($events));
        $model->assertCallCount(2);
        $this->assertSame(0, PlanProposal::query()->count());
    }

    public function test_a_mistake_in_the_plan_has_one_more_chance_than_something_not_allowed(): void
    {
        $bad = fn () => $this->plan('api', ['../fuera']);
        $model = $this->fakeModel($bad(), $bad(), $bad(), new AssistantMessage('no debería llegar'));

        $events = $this->chat('Hazlo');

        $this->assertSame('AGENT_REJECTION_LIMIT', end($events)[1]['code']);
        $model->assertCallCount(3);
    }

    public function test_a_plan_whose_instructions_ask_for_a_forbidden_folder_is_never_offered_for_approval(): void
    {
        $this->fakeModel($this->plan('api', prompt: 'Usa git_diff ../uno'), $this->plan('api'));

        $events = $this->chat('Hazlo');

        $this->assertContains('plan_rejected', array_column(array_column($events, 1), 'type'));
        $this->assertSame('Revisa', PlanProposal::query()->sole()->plan['stages'][0]['prompt']);
    }

    public function test_insisting_on_a_forbidden_folder_in_the_instructions_stops_the_chat(): void
    {
        $bad = fn () => $this->plan('api', prompt: 'Lee /etc/passwd');
        $this->fakeModel($bad(), $bad(), new AssistantMessage('no debería llegar'));

        $events = $this->chat('Hazlo');

        $this->assertSame('AGENT_NOT_AUTHORIZED', end($events)[1]['code']);
        $this->assertSame(0, PlanProposal::query()->count());
    }

    public function test_a_new_message_starts_the_count_again(): void
    {
        $model = $this->fakeModel($this->plan('ajeno'), $this->plan('ajeno'));
        $this->chat('Hazlo');
        $model->addResponses($this->plan('ajeno'), new AssistantMessage('No tienes ese repositorio.'));

        $events = $this->chat('Prueba otra vez');

        $this->assertSame('done', end($events)[0]);
    }

    public function test_the_limit_reaches_a_caller_without_streaming(): void
    {
        $this->fakeModel($this->plan('ajeno'), $this->plan('ajeno'));

        $this->expectExceptionObject(AgentLimitReached::unauthorized(2));

        iterator_to_array(app(ConversationTurn::class)->stream($this->conversation, 'Hazlo'), false);
    }

    public function test_a_plan_the_user_rejects_does_not_count_against_the_agent(): void
    {
        config(['agent.limits.chat' => ['steps' => 10, 'rejections' => 1, 'unauthorized' => 1]]);
        $this->fakeModel($this->plan('api'), new AssistantMessage('Entendido.'));
        $this->chat('Hazlo');

        $this->postJson('/api/plans/'.PlanProposal::query()->sole()->id.'/reject', ['reason' => 'Otro día'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected');
    }

    public function test_a_message_that_discards_a_plan_starts_the_count_again_and_is_not_a_failed_step(): void
    {
        $model = $this->fakeModel($this->plan('ajeno'), $this->plan('api'), $this->plan('ajeno'), new AssistantMessage('Entendido.'));
        $this->chat('Hazlo');

        $events = $this->chat('Cámbialo');

        $this->assertSame('done', end($events)[0]);
        $model->assertCallCount(4);
        // Solo el plan que Laravel rechazó es un paso fallido; el que descartó el usuario no.
        $this->assertSame(['plan_rejected'], array_column(array_column($events, 1), 'type'));
    }

    #[TestWith(['plan.create'])]
    #[TestWith(['repository.write'])]
    public function test_asking_twice_without_the_permission_stops_the_chat(string $permission): void
    {
        Permission::query()->where('name', $permission)->sole()->roles()->detach();
        if ($permission === 'plan.create') {
            // Le queda otro repositorio donde proponer, así que la herramienta sigue disponible.
            $role = Role::factory()->create()->allow(...array_keys(PermissionCatalog::PERMISSIONS));
            $role->agents()->attach(Agent::query()->where('slug', 'coder')->value('id'));
            User::query()->whereKey($this->conversation->user_id)->sole()->repositories()->sync([Repository::query()->where('slug', 'web')->value('id') => ['role_id' => $role->id]]);
        }
        $this->fakeModel($this->plan('api'), $this->plan('api'), new AssistantMessage('no debería llegar'));

        $events = $this->chat('Hazlo');

        $this->assertSame('AGENT_NOT_AUTHORIZED', end($events)[1]['code']);
    }

    public function test_a_stage_that_asks_twice_for_something_not_allowed_fails_without_retries(): void
    {
        config(['queue.default' => 'database']);
        $model = $this->fakeModel($this->command(['/etc/passwd']), $this->command(['--output=/tmp/x']), new AssistantMessage('no debería llegar'));

        $this->startStage();
        $this->work();
        $this->travel(5)->minutes();
        $this->work();

        $stage = ExecutionStage::query()->sole();
        $this->assertSame([StageStatus::Failed, 1, 'Se detuvo al agente: pidió 2 veces algo que no está permitido.'], [$stage->estado, $stage->intentos, $stage->error]);
        $model->assertCallCount(2);
    }

    public function test_a_stage_can_correct_missing_files_until_its_limit(): void
    {
        $missing = fn () => $this->command(['src/no-existe.php']);
        $model = $this->fakeModel($missing(), $missing(), $missing(), $this->command([]), new AssistantMessage('Listo.'));

        $this->startStage();

        $this->assertSame(StageStatus::Completed, ExecutionStage::query()->sole()->estado);
        $model->assertCallCount(5);
    }

    public function test_a_retry_does_not_reset_the_count(): void
    {
        config(['queue.default' => 'database']);
        // Pide algo no permitido y después el proveedor se cae: la etapa se reintenta.
        $model = $this->fakeModel($this->command(['/etc/passwd']));
        $this->startStage();
        $this->work();
        $this->assertSame(StageStatus::Retrying, ExecutionStage::query()->sole()->estado);

        $model->addResponses($this->command(['/etc/passwd']), new AssistantMessage('no debería llegar'));
        $this->travel(15)->seconds();
        $this->work();

        $this->assertSame([StageStatus::Failed, 2], [ExecutionStage::query()->sole()->estado, ExecutionStage::query()->sole()->intentos]);
        $this->assertSame(1, AgentMessage::query()->where('thread_id', ExecutionStage::query()->sole()->id)->where('content', 'like', '%Revisa%')->count());
    }

    public function test_valid_commands_also_have_a_limit(): void
    {
        config(['agent.limits.stage' => ['steps' => 3, 'rejections' => 4, 'unauthorized' => 2]]);
        $model = $this->fakeModel(...array_map(fn () => $this->command([]), range(1, 5)));

        $this->startStage();

        $this->assertSame('Se detuvo al agente: llegó a su límite de 3 pasos.', ExecutionStage::query()->sole()->error);
        $model->assertCallCount(3);
    }

    /** @param  list<string>  $paths */
    private function plan(string $repository, array $paths = ['src/'], string $prompt = 'Revisa'): ToolCallMessage
    {
        return $this->toolCall('registrar_plan', ['pipelineId' => 'p', 'stages' => [['id' => 'a', 'prompt' => $prompt, 'agent' => 'coder', 'repository' => $repository, 'dependsOn' => [], 'paths' => $paths]]]);
    }

    /** @param  list<string>  $arguments */
    private function command(array $arguments): ToolCallMessage
    {
        return $this->toolCall('ejecutar_comando', ['comando' => 'git_status', 'argumentos' => $arguments]);
    }

    /** @param  array<string, mixed>  $inputs */
    private function toolCall(string $tool, array $inputs): ToolCallMessage
    {
        return new ToolCallMessage(null, [new ToolCall($tool, 'call-'.$this->calls++, $inputs)]);
    }

    /** @return list<array{string, array<string, mixed>}> */
    private function chat(string $message): array
    {
        $events = self::events($this->postJson('/api/chat', ['message' => $message, 'conversationId' => $this->conversation->id]));

        return $events;
    }

    private function startStage(): void
    {
        $plan = ['pipelineId' => 'p', 'stages' => [['id' => 'a', 'prompt' => 'Revisa', 'agent' => 'coder', 'repository' => 'api', 'dependsOn' => [], 'paths' => ['src/']]]];
        $context = RunContext::for($this->conversation);
        $validation = app(PlanValidator::class)->validate($plan, app(PlanCatalog::class)->for($context->userId));
        app(PlanExecution::class)->start(app(PlanRegistry::class)->register($plan, $validation, $context));
    }

    private function work(): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0]);
    }
}
