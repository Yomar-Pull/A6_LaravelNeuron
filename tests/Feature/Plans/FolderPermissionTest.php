<?php

namespace Tests\Feature\Plans;

use App\Enums\StageStatus;
use App\Models\Agent;
use App\Models\Conversation;
use App\Models\ExecutionStage;
use App\Models\Repository;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserPermission;
use App\Services\Agent\RunContext;
use App\Services\Agent\Tools\ExecutionPlanTool;
use App\Services\Plans\Catalog;
use App\Services\Plans\PlanCatalog;
use App\Services\Plans\PlanExecution;
use App\Services\Plans\PlanRegistry;
use App\Services\Plans\PlanRejected;
use App\Services\Plans\PlanValidator;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Tools\ToolCall;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * Los permisos por carpeta y nivel. El rol de la persona da coder y leer `docs`; ella además puede
 * escribir en `src`. No tiene nada en `config`.
 */
class FolderPermissionTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    private Role $role;

    private Repository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::factory()->create();
        app(TenantContext::class)->set($this->tenant);
        $this->user = User::factory()->for($this->tenant)->create();
        $this->role = Role::factory()->create();
        $this->user->roles()->attach($this->role);
        $this->repository = Repository::factory()->create(['slug' => 'api']);
        RolePermission::create(['rol_id' => $this->role->id, 'agente_id' => Agent::factory()->create(['slug' => 'coder'])->id]);
        RolePermission::create(['rol_id' => $this->role->id, 'repositorio_id' => $this->repository->id, 'ruta' => 'docs/', 'nivel' => 'leer']);
        UserPermission::create(['user_id' => $this->user->id, 'repositorio_id' => $this->repository->id, 'ruta' => 'src', 'nivel' => 'escribir']);
    }

    #[TestWith(['docs/', 'leer', null])]
    #[TestWith(['docs/guia.md', 'leer', null])]
    #[TestWith(['docs/', 'escribir', 'SOLO_LECTURA'])]
    #[TestWith(['src/', 'escribir', null])]
    #[TestWith(['src/a/b.php', 'leer', null])]
    #[TestWith(['config/', 'leer', 'CARPETA_NO_AUTORIZADA'])]
    #[TestWith(['src2/', 'leer', 'CARPETA_NO_AUTORIZADA'])]
    #[TestWith(['docs/', null, 'SOLO_LECTURA'])]
    public function test_a_plan_needs_the_level_in_each_of_its_folders(string $path, ?string $access, ?string $code): void
    {
        $this->assertSame($code, $this->rejection($path, $access));
    }

    public function test_the_higher_level_wins_and_repeated_permissions_count_once(): void
    {
        UserPermission::create(['user_id' => $this->user->id, 'repositorio_id' => $this->repository->id, 'ruta' => 'docs', 'nivel' => 'escribir']);
        RolePermission::create(['rol_id' => $this->role->id, 'repositorio_id' => $this->repository->id, 'ruta' => 'src', 'nivel' => 'escribir']);

        $this->assertNull($this->rejection('docs/', 'escribir'));
        $this->assertSame('- api: escribir en docs/; leer en docs/; escribir en src/', $this->catalog()->repositoryGuide());
    }

    public function test_the_permissions_of_another_person_or_role_do_not_count(): void
    {
        $other = User::factory()->for($this->tenant)->create();
        UserPermission::create(['user_id' => $other->id, 'repositorio_id' => $this->repository->id, 'nivel' => 'escribir']);
        RolePermission::create(['rol_id' => Role::factory()->create()->id, 'repositorio_id' => $this->repository->id, 'nivel' => 'escribir']);

        $this->assertSame('CARPETA_NO_AUTORIZADA', $this->rejection('config/', 'leer'));
    }

    public function test_the_model_is_told_what_the_user_can_do_in_each_folder(): void
    {
        $conversation = Conversation::factory()->for($this->tenant)->for($this->user)->create();
        $schema = app(ExecutionPlanTool::class)->for(RunContext::for($conversation))->getInputSchema();

        $this->assertStringContainsString('- api: leer en docs/; escribir en src/', json_decode(json_encode($schema), true)['properties']['stages']['items']['properties']['repository']['description']);
    }

    public function test_a_level_lowered_after_approval_stops_the_stage_before_any_command(): void
    {
        Process::fake();
        $this->giveAiKey($this->user);
        $this->fakeModel(new ToolCallMessage(null, [new ToolCall('ejecutar_comando', 'c1', ['comando' => 'git_status'])]), new AssistantMessage('no debería llegar'));
        $context = RunContext::for(Conversation::factory()->for($this->tenant)->for($this->user)->create());
        $plan = $this->plan('src/', 'escribir');
        $validation = app(PlanValidator::class)->validate($plan, $this->catalog());
        UserPermission::query()->update(['nivel' => 'leer']);

        app(PlanExecution::class)->start(app(PlanRegistry::class)->register($plan, $validation, $context));

        app(TenantContext::class)->set($this->tenant);
        $this->assertSame([StageStatus::Failed, 'escribir'], [ExecutionStage::query()->sole()->estado, ExecutionStage::query()->sole()->acceso]);
        Process::assertNothingRan();
    }

    public function test_a_permission_cannot_point_outside_the_repository(): void
    {
        $this->expectException(InvalidArgumentException::class);

        UserPermission::create(['user_id' => $this->user->id, 'repositorio_id' => $this->repository->id, 'ruta' => '../otro']);
    }

    /** Volver a una tabla y otra vez a dos no amplía nada: lo de una carpeta o solo lectura no cabe y se pierde. */
    public function test_the_old_table_keeps_its_permissions_and_never_widens_them(): void
    {
        $whole = Repository::factory()->create(['slug' => 'web']);
        UserPermission::create(['user_id' => $this->user->id, 'repositorio_id' => $whole->id, 'nivel' => 'escribir']);
        $migration = require glob(database_path('migrations/*_split_permisos_by_role_and_user.php'))[0];

        $migration->down();
        $this->assertSame(2, DB::table('permisos')->count());
        $migration->up();

        $this->assertSame(['coder'], $this->catalog()->agentSlugs());
        $this->assertSame('- web: escribir en todo', $this->catalog()->repositoryGuide());
    }

    private function catalog(): Catalog
    {
        return app(PlanCatalog::class)->for($this->tenant->id, $this->user->id);
    }

    /** @return array<string, mixed> */
    private function plan(string $path, ?string $access): array
    {
        return ['pipelineId' => 'p', 'stages' => [array_filter(['id' => 'a', 'prompt' => 'Haz', 'agent' => 'coder', 'repository' => 'api', 'access' => $access, 'dependsOn' => [], 'paths' => [$path]], fn ($value) => $value !== null)]];
    }

    private function rejection(string $path, ?string $access): ?string
    {
        try {
            app(PlanValidator::class)->validate($this->plan($path, $access), $this->catalog());

            return null;
        } catch (PlanRejected $rejected) {
            return $rejected->details['etapas'][0]['motivos'][0]['codigo'];
        }
    }
}
