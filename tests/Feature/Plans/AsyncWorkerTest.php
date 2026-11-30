<?php

namespace Tests\Feature\Plans;

use App\Enums\StageStatus;
use App\Models\Agent;
use App\Models\AgentMessage;
use App\Models\Conversation;
use App\Models\ExecutionPlan;
use App\Models\ExecutionStage;
use App\Models\Permission;
use App\Models\Repository;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Agent\RunContext;
use App\Services\Plans\PlanCatalog;
use App\Services\Plans\PlanExecution;
use App\Services\Plans\PlanRegistry;
use App\Services\Plans\PlanValidator;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * El worker asíncrono (`queue:work-async`) corre muchas etapas a la vez en un solo proceso, con etapas
 * de tres usuarios (dos del mismo tenant y uno de otro) mezcladas, y se lo mata a mitad (SIGKILL). Un
 * worker nuevo termina el trabajo: las etapas que ya habían terminado no vuelven a llamar al modelo,
 * ninguna se duplica, cada respuesta llega a su etapa, cada historial queda en su tenant y cada llamada
 * al modelo sale con la clave de IA de quien pidió el plan.
 *
 * Sin llave ni red: el modelo es tests/Support/fake-anthropic-async.php. Base SQLite en archivo, porque
 * el worker es otro proceso.
 */
class AsyncWorkerTest extends TestCase
{
    private const MODEL_SECONDS = 3;
    private const CONCURRENCY = 100;
    private string $database;
    private string $log;
    private string $keyLog;
    /** @var array<int, string> la clave de cada usuario */
    private array $keys = [];
    /** @var array<string, string> */
    private array $env;
    /** @var list<Process> */
    private array $processes = [];
    protected function setUp(): void
    {
        parent::setUp();
        $this->database = tempnam(sys_get_temp_dir(), 'a6-async-').'.sqlite';
        $this->log = tempnam(sys_get_temp_dir(), 'a6-async-llamadas-');
        $this->keyLog = tempnam(sys_get_temp_dir(), 'a6-async-claves-');
        touch($this->database);
        $port = self::freePort();
        $this->env = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $this->database,
            'QUEUE_CONNECTION' => 'database',
            'CACHE_STORE' => 'array',
            // Corto para la prueba: el job del worker muerto vuelve a la cola y su lease vence en segundos.
            'DB_QUEUE_RETRY_AFTER' => '8',
            'AGENT_LEASE_SECONDS' => '5',
            'AGENT_HTTP_CLIENT' => 'amp',
            'AGENT_BASE_URL' => "http://127.0.0.1:{$port}/v1",
        ];
        (new Process(['php', 'artisan', 'migrate:fresh', '--seed', '--force'], base_path(), $this->env))->mustRun();
        $this->start(['php', base_path('tests/Support/fake-anthropic-async.php'), (string) $port], [
            'FAKE_ANTHROPIC_DELAY' => (string) self::MODEL_SECONDS,
            'FAKE_ANTHROPIC_LOG' => $this->log,
            'FAKE_ANTHROPIC_KEY_LOG' => $this->keyLog,
        ]);
        config(['database.connections.sqlite.database' => $this->database, 'queue.default' => 'database']);
        DB::purge('sqlite');
    }
    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            $process->stop(2);
        }
        DB::purge('sqlite');
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->database.$suffix);
        }
        @unlink($this->log);
        @unlink($this->keyLog);
        parent::tearDown();
    }
    public function test_one_process_runs_two_hundred_stages_of_two_tenants_and_a_new_one_finishes_after_a_kill(): void
    {
        $yomar = Tenant::query()->where('slug', 'yomar')->firstOrFail();
        $luis = $this->conversationOf($yomar, User::query()->where('email', 'luis@example.com')->firstOrFail());
        $demo = $this->conversationOf($yomar, User::query()->where('email', 'demo@example.com')->firstOrFail());
        $otro = $this->conversationOf($tenant = Tenant::query()->where('slug', 'otro-tenant')->firstOrFail(), $this->grantCoderOnApi($tenant));
        // Los planes se alternan entre usuarios y tenants: cada tanda del worker mezcla jobs de los tres.
        foreach (range(1, 5) as $plan) {
            $this->createPlan($plan % 2 === 1 ? $luis : $demo, $plan);
            $this->createPlan($otro, $plan);
        }
        $this->assertSame(200, ExecutionStage::withoutTenantScope()->count());

        $worker = $this->start(['php', 'artisan', 'queue:work-async', '--concurrency='.self::CONCURRENCY, '--sleep=0.2'], $this->env);
        // Primera tanda terminada y la segunda a mitad: ahí se mata el proceso, sin aviso.
        $this->waitUntil(fn () => $this->countStages(StageStatus::Completed) >= self::CONCURRENCY
            && $this->countStages(StageStatus::Running) > 0);
        $worker->signal(SIGKILL);
        $completedBeforeKill = ExecutionStage::withoutTenantScope()->where('estado', StageStatus::Completed)->pluck('prompt')->all();
        $runningAtKill = $this->countStages(StageStatus::Running);

        $this->start(['php', 'artisan', 'queue:work-async', '--concurrency='.self::CONCURRENCY, '--sleep=0.2'], $this->env);
        $this->waitUntil(fn () => $this->countStages(StageStatus::Completed) === 200, 90);

        $calls = array_count_values(array_filter(explode("\n", (string) file_get_contents($this->log))));
        fwrite(STDERR, sprintf("\n200 etapas de 2 tenants en un proceso; matado con %d terminadas y %d a mitad; llamadas al modelo: %d\n",
            count($completedBeforeKill), $runningAtKill, array_sum($calls)));
        $this->assertGreaterThan(0, $runningAtKill);
        // Lo que ya había terminado no se vuelve a pedir al modelo.
        foreach ($completedBeforeKill as $prompt) {
            $this->assertSame(1, $calls[$prompt]);
        }
        $this->assertLessThanOrEqual(200 + $runningAtKill, array_sum($calls));
        foreach (ExecutionStage::withoutTenantScope()->get() as $stage) {
            // Cada respuesta llegó a su etapa, sin duplicar mensajes, y su historial quedó en su tenant.
            $this->assertSame("Hecho: {$stage->prompt}", $stage->respuesta);
            $messages = AgentMessage::withoutTenantScope()->where('thread_id', $stage->id)->orderBy('id')->get();
            $this->assertSame(['user', 'assistant'], $messages->pluck('role')->all());
            $this->assertSame([$stage->tenant_id], $messages->pluck('tenant_id')->unique()->values()->all());
        }
        $this->assertSame(10, ExecutionPlan::withoutTenantScope()->where('estado', 'completado')->count());
        $this->assertEachCallUsedTheKeyOfItsUser();
    }
    /** Cada llamada al modelo llegó con la clave de quien pidió el plan de esa etapa, nunca con otra. */
    private function assertEachCallUsedTheKeyOfItsUser(): void
    {
        $expected = [];
        foreach (ExecutionStage::withoutTenantScope()->get() as $stage) {
            $plan = ExecutionPlan::withoutTenantScope()->findOrFail($stage->plan_id);
            $expected[$stage->prompt] = $this->keys[Conversation::withoutTenantScope()->findOrFail($plan->conversacion_id)->user_id];
        }
        $calls = array_filter(explode("\n", (string) file_get_contents($this->keyLog)));
        $this->assertGreaterThanOrEqual(200, count($calls));
        foreach ($calls as $call) {
            [$prompt, $key] = explode("\t", $call);
            $this->assertSame($expected[$prompt], $key, "La etapa \"{$prompt}\" llamó al modelo con la clave de otro usuario.");
        }
        $this->assertCount(3, array_unique(array_values($expected)));
    }
    /** Una conversación del usuario, que antes configura su propia clave de IA. */
    private function conversationOf(Tenant $tenant, User $user): Conversation
    {
        app(TenantContext::class)->set($tenant);
        $this->keys[$user->id] = "clave-de-{$user->id}-".str_repeat('x', 20);
        $this->giveAiKey($user, $this->keys[$user->id]);

        return Conversation::factory()->for($tenant)->for($user)->create();
    }
    /** Un plan de 20 etapas independientes en la conversación. */
    private function createPlan(Conversation $conversation, int $plan): void
    {
        $tenant = Tenant::query()->findOrFail($conversation->tenant_id);
        app(TenantContext::class)->set($tenant);
        $context = RunContext::for($conversation);
        $definition = ['pipelineId' => "plan-{$plan}", 'stages' => array_map(fn (int $stage) => [
            'id' => "e{$stage}", 'prompt' => "Trabajo {$tenant->slug}-{$plan}-{$stage}", 'agent' => 'coder',
            'repository' => 'api', 'dependsOn' => [], 'paths' => ['src/'],
        ], range(1, 20))];
        $validation = app(PlanValidator::class)->validate($definition, app(PlanCatalog::class)->for($context->tenantId, $context->userId));
        app(PlanExecution::class)->start(app(PlanRegistry::class)->register($definition, $validation, $context));
    }
    /** El seeder no da permisos en "otro": su usuario recibe el agente coder y el repo api. */
    private function grantCoderOnApi(Tenant $tenant): User
    {
        app(TenantContext::class)->set($tenant);
        $user = User::query()->where('email', 'otro@example.com')->firstOrFail();
        Permission::create(['user_id' => $user->id, 'agente_id' => Agent::factory()->for($tenant)->create(['slug' => 'coder'])->id]);
        Permission::create(['user_id' => $user->id, 'repositorio_id' => Repository::factory()->for($tenant)->create(['slug' => 'api'])->id]);

        return $user;
    }
    private function countStages(StageStatus $status): int
    {
        return ExecutionStage::withoutTenantScope()->where('estado', $status)->count();
    }
    private function waitUntil(callable $condition, int $seconds = 30): void
    {
        $deadline = microtime(true) + $seconds;
        while (! $condition()) {
            if (microtime(true) > $deadline) {
                $this->fail('No pasó a tiempo. Procesos: '.implode("\n", array_map(fn (Process $p) => $p->getErrorOutput().$p->getOutput(), $this->processes)));
            }
            usleep(200_000);
        }
    }
    /** @param  array<string, string>  $env */
    private function start(array $command, array $env): Process
    {
        $process = new Process($command, base_path(), $env);
        $process->start();
        $this->processes[] = $process;

        return $process;
    }
    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }
}
