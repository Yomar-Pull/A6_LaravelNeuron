<?php

namespace Tests\Feature\Plans;

use App\Enums\StageStatus;
use App\Models\Agent;
use App\Models\Conversation;
use App\Models\ExecutionStage;
use App\Models\Permission;
use App\Models\Repository;
use App\Models\Role;
use App\Models\User;
use App\Services\Agent\RunContext;
use App\Services\Agent\Tools\ExecutionPlanTool;
use App\Services\Plans\Catalog;
use App\Services\Plans\PermissionCatalog;
use App\Services\Plans\PlanCatalog;
use App\Services\Plans\PlanExecution;
use App\Services\Plans\PlanRegistry;
use App\Services\Plans\PlanRejected;
use App\Services\Plans\PlanValidator;
use Illuminate\Support\Facades\Process;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Tools\ToolCall;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Los roles de A5. La persona tiene el rol `lector` en la empresa (revisor, leer `docs`) y el rol `dev`
 * (coder, escribir) solo en `api`. No tiene nada en `web`.
 */
class RoleAccessTest extends TestCase
{
    use InteractsWithTenants;

    private User $user;

    private Role $reader;

    private Role $dev;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enterTenant($this->createTenant('yomar'));
        $this->user = User::factory()->create();
        $repositories = collect(['api', 'docs', 'web'])->mapWithKeys(fn (string $slug) => [$slug => Repository::factory()->create(['slug' => $slug])]);
        $this->reader = Role::factory()->create(['name' => 'lector'])->allow('repository.read', 'plan.create', 'plan.approve');
        $this->reader->agents()->attach(Agent::factory()->create(['slug' => 'revisor']));
        $this->reader->repositories()->attach($repositories['docs']);
        $this->dev = Role::factory()->create(['name' => 'dev'])->allow(...array_keys(PermissionCatalog::PERMISSIONS));
        $this->dev->agents()->attach(Agent::factory()->create(['slug' => 'coder']));
        $this->user->roles()->attach($this->reader);
        $this->user->repositories()->attach($repositories['api'], ['role_id' => $this->dev->id]);
    }

    public function test_each_role_counts_only_in_its_repositories(): void
    {
        $this->assertSame([], $this->rejections('api', 'coder', 'escribir'));
        $this->assertSame([], $this->rejections('docs', 'revisor', 'leer'));
        $this->assertSame(['SOLO_LECTURA'], $this->rejections('docs', 'revisor', 'escribir'));
        // Sin decirlo, cuenta como escribir.
        $this->assertSame(['SOLO_LECTURA'], $this->rejections('docs', 'revisor', null));
        // Los agentes de un rol no pasan a los repositorios de otro.
        $this->assertSame(['AGENTE_NO_AUTORIZADO'], $this->rejections('docs', 'coder', 'leer'));
        $this->assertSame(['AGENTE_NO_AUTORIZADO'], $this->rejections('api', 'revisor', 'leer'));
        $this->assertSame(['DESTINO_NO_AUTORIZADO'], $this->rejections('web', 'coder', 'leer'));
    }

    public function test_roles_in_the_same_repository_add_up(): void
    {
        $this->reader->repositories()->attach(Repository::query()->where('slug', 'api')->sole());

        $this->assertSame([], $this->rejections('api', 'revisor', 'escribir'));
        $this->assertSame(['SOLO_LECTURA'], $this->rejections('docs', 'revisor', 'escribir'));
    }

    public function test_a_role_for_all_repositories_counts_in_each_one_but_only_for_who_has_it(): void
    {
        $this->reader->update(['all_repositories' => true]);
        $other = User::factory()->create();

        $this->assertSame(['api', 'docs', 'web'], $this->catalog()->repositorySlugs());
        $this->assertSame([], $this->rejections('web', 'revisor', 'leer'));
        $this->assertSame([], app(PlanCatalog::class)->for($other->id)->repositorySlugs());
    }

    public function test_a_role_of_one_repository_that_is_for_all_repositories_stays_in_that_one(): void
    {
        $this->dev->update(['all_repositories' => true]);

        $this->assertSame(['api', 'docs'], $this->catalog()->repositorySlugs());
    }

    public function test_without_read_the_repository_does_not_exist_even_with_write(): void
    {
        $this->dev->permissions()->detach(Permission::query()->where('name', 'repository.read')->sole());

        $this->assertSame(['docs'], $this->catalog()->repositorySlugs());
        $this->assertSame(['revisor'], $this->catalog()->agentSlugs());
        $this->assertContains('DESTINO_NO_AUTORIZADO', $this->rejections('api', 'coder', 'escribir'));
    }

    public function test_proposing_needs_plan_create_and_approving_needs_plan_approve(): void
    {
        $this->dev->permissions()->detach(Permission::query()->where('name', 'plan.approve')->sole());
        $this->assertSame([], $this->rejections('api', 'coder', 'escribir'));
        $this->assertSame(['APROBACION_NO_AUTORIZADA'], $this->rejections('api', 'coder', 'escribir', approving: true));

        $this->dev->permissions()->detach(Permission::query()->where('name', 'plan.create')->sole());
        $this->assertSame(['PLAN_NO_AUTORIZADO'], $this->rejections('api', 'coder', 'escribir'));
        $this->assertSame(['docs'], $this->catalog()->plannableSlugs());
    }

    public function test_the_model_is_told_the_agents_and_level_of_each_repository(): void
    {
        $conversation = Conversation::factory()->for($this->user)->create();
        $schema = app(ExecutionPlanTool::class)->for(RunContext::for($conversation))->getInputSchema();

        $this->assertStringContainsString("- api: leer y escribir; agentes: coder\n- docs: solo leer; agentes: revisor", json_decode(json_encode($schema), true)['properties']['stages']['items']['properties']['repository']['description']);
    }

    public function test_write_removed_after_approval_stops_the_stage_before_any_command(): void
    {
        Process::fake();
        $this->giveAiKey($this->user);
        $this->fakeModel(new ToolCallMessage(null, [new ToolCall('ejecutar_comando', 'c1', ['comando' => 'git_status'])]), new AssistantMessage('no debería llegar'));
        $context = RunContext::for(Conversation::factory()->for($this->user)->create());
        $plan = $this->plan('api', 'coder', 'escribir');
        $validation = app(PlanValidator::class)->validate($plan, $this->catalog());
        $this->dev->permissions()->detach(Permission::query()->where('name', 'repository.write')->sole());

        app(PlanExecution::class)->start(app(PlanRegistry::class)->register($plan, $validation, $context));

        $this->assertSame(StageStatus::Failed, ExecutionStage::query()->sole()->estado);
        Process::assertNothingRan();
    }

    private function catalog(): Catalog
    {
        return app(PlanCatalog::class)->for($this->user->id);
    }

    /** @return array<string, mixed> */
    private function plan(string $repository, string $agent, ?string $access): array
    {
        return ['pipelineId' => 'p', 'stages' => [array_filter(['id' => 'a', 'prompt' => 'Haz', 'agent' => $agent, 'repository' => $repository, 'access' => $access, 'dependsOn' => [], 'paths' => ['src/']], fn ($value) => $value !== null)]];
    }

    /** @return list<string> */
    private function rejections(string $repository, string $agent, ?string $access, bool $approving = false): array
    {
        try {
            app(PlanValidator::class)->validate($this->plan($repository, $agent, $access), $this->catalog(), $approving);

            return [];
        } catch (PlanRejected $rejected) {
            return array_column($rejected->details['etapas'][0]['motivos'], 'codigo');
        }
    }
}
