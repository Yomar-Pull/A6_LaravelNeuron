<?php

namespace Tests\Feature\Plans;

use App\Enums\StageStatus;
use App\Models\Agent;
use App\Models\AgentMessage;
use App\Models\AiKey;
use App\Models\Conversation;
use App\Models\ExecutionPlan;
use App\Models\ExecutionStage;
use App\Models\Repository;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserPermission;
use App\Services\Agent\RunContext;
use App\Services\Plans\PlanCatalog;
use App\Services\Plans\PlanExecution;
use App\Services\Plans\PlanRegistry;
use App\Services\Plans\PlanValidator;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Throwable;

/**
 * Las etapas en workers reales sobre Redis, como los de Horizon (`queue:work redis`): varias a la vez,
 * cada una en su proceso.
 *
 * Necesita Redis (`docker compose run --rm app php artisan test`); sin él se salta. Usa la base 9 de
 * Redis y un prefijo propio, y SQLite en archivo, porque los workers son otros procesos. El modelo es
 * tests/Support/fake-anthropic.php, uno por worker: sin llave ni red.
 */
class TenantWorkersTest extends TestCase
{
    private const MODEL_SECONDS = 2;
    private string $database;
    private string $log;
    private string $keyLog;
    /** @var array<int, string> la clave que responde de cada usuario */
    private array $keys = [];
    /** @var array<int, string> la clave de un proveedor caído de cada usuario, que el agente prueba primero */
    private array $brokenKeys = [];
    /** @var array<string, string> */
    private array $env;
    /** @var list<Process> */
    private array $processes = [];
    private int $workers = 0;
    protected function setUp(): void
    {
        parent::setUp();
        $prefix = 'a6-prueba-'.Str::lower(Str::random(8)).':';
        config([
            'queue.default' => 'redis',
            'database.redis.default.database' => 9,
            'database.redis.options.prefix' => $prefix,
        ]);
        app('redis')->purge('default');
        try {
            Redis::connection()->ping();
        } catch (Throwable) {
            $this->markTestSkipped('Necesita Redis: docker compose run --rm app php artisan test');
        }
        $this->database = tempnam(sys_get_temp_dir(), 'a6-workers-').'.sqlite';
        $this->log = tempnam(sys_get_temp_dir(), 'a6-workers-llamadas-');
        $this->keyLog = tempnam(sys_get_temp_dir(), 'a6-workers-claves-');
        touch($this->database);
        $this->env = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $this->database,
            'QUEUE_CONNECTION' => 'redis',
            'REDIS_DB' => '9',
            'REDIS_PREFIX' => $prefix,
            'CACHE_STORE' => 'array',
            // Corto para la prueba: la etapa del worker muerto vuelve a la cola y su lease vence en segundos.
            'AGENT_LEASE_SECONDS' => '5',
            'REDIS_QUEUE_RETRY_AFTER' => '8',
        ];
        (new Process(['php', 'artisan', 'migrate:fresh', '--seed', '--force'], base_path(), $this->env))->mustRun();
        config(['database.connections.sqlite.database' => $this->database]);
        DB::purge('sqlite');
    }
    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            $process->stop(2);
        }
        if (isset($this->database)) {
            Redis::connection()->flushdb();
            DB::purge('sqlite');
            foreach (['', '-wal', '-shm'] as $suffix) {
                @unlink($this->database.$suffix);
            }
            @unlink($this->log);
            @unlink($this->keyLog);
        }
        parent::tearDown();
    }
    public function test_stages_of_two_tenants_finish_after_a_killed_worker_without_repeating_calls(): void
    {
        $yomar = Tenant::query()->where('slug', 'yomar')->firstOrFail();
        $luis = $this->conversationOf($yomar, User::query()->where('email', 'luis@example.com')->firstOrFail());
        $demo = $this->conversationOf($yomar, User::query()->where('email', 'demo@example.com')->firstOrFail());
        $otro = $this->conversationOf($tenant = Tenant::query()->where('slug', 'otro-tenant')->firstOrFail(), $this->grantCoderOnApi($tenant));
        foreach (range(1, 2) as $plan) {
            $this->createPlan($luis, "luis-{$plan}", 4);
            $this->createPlan($demo, "demo-{$plan}", 4);
            $this->createPlan($otro, "otro-{$plan}", 4);
        }
        $this->assertSame(24, ExecutionStage::withoutTenantScope()->count());

        $workers = $this->startWorkers(4);
        // Algunas etapas terminadas y otras a mitad: ahí se mata un worker, sin aviso, y entra otro.
        $this->waitUntil(fn () => $this->countStages(StageStatus::Completed) >= 4 && $this->countStages(StageStatus::Running) > 0);
        $workers[0]->signal(SIGKILL);
        $completedBeforeKill = ExecutionStage::withoutTenantScope()->where('estado', StageStatus::Completed)->pluck('prompt')->all();
        $this->startWorkers(1);
        $this->waitUntil(fn () => $this->countStages(StageStatus::Completed) === 24, 120);

        $calls = array_count_values(array_filter(explode("\n", (string) file_get_contents($this->log))));
        // Lo que ya había terminado no se vuelve a pedir al modelo; a lo sumo se repite lo que estaba a mitad.
        foreach ($completedBeforeKill as $prompt) {
            $this->assertSame(1, $calls[$prompt]);
        }
        $this->assertLessThanOrEqual(24 + 1, array_sum($calls));
        foreach (ExecutionStage::withoutTenantScope()->get() as $stage) {
            // Cada respuesta llegó a su etapa, sin duplicar mensajes, y su historial quedó en su tenant.
            $this->assertSame("Hecho: {$stage->prompt}", $stage->respuesta);
            $messages = AgentMessage::withoutTenantScope()->where('thread_id', $stage->id)->orderBy('id')->get();
            $this->assertSame(['user', 'assistant'], $messages->pluck('role')->all());
            $this->assertSame([$stage->tenant_id], $messages->pluck('tenant_id')->unique()->values()->all());
        }
        $this->assertSame(6, ExecutionPlan::withoutTenantScope()->where('estado', 'completado')->count());
        $this->assertEachCallUsedTheKeyOfItsUser();
    }
    /**
     * Cada llamada al modelo llegó con una clave de quien pidió el plan de esa etapa, nunca con la de otro:
     * primero su clave caída (503) y, al fallar, su clave buena.
     */
    private function assertEachCallUsedTheKeyOfItsUser(): void
    {
        $expected = [];
        foreach (ExecutionStage::withoutTenantScope()->get() as $stage) {
            $plan = ExecutionPlan::withoutTenantScope()->findOrFail($stage->plan_id);
            $userId = Conversation::withoutTenantScope()->findOrFail($plan->conversacion_id)->user_id;
            $expected[$stage->prompt] = [$this->brokenKeys[$userId], $this->keys[$userId]];
        }
        $calls = array_filter(explode("\n", (string) file_get_contents($this->keyLog)));
        // 24 etapas: cada una prueba su clave caída y después la buena.
        $this->assertGreaterThanOrEqual(48, count($calls));
        $broken = 0;
        foreach ($calls as $call) {
            [$prompt, $key] = explode("\t", $call);
            $this->assertContains($key, $expected[$prompt], "La etapa \"{$prompt}\" llamó al modelo con la clave de otro usuario.");
            $broken += (int) ($key === $expected[$prompt][0]);
        }
        // Cada etapa probó antes la clave caída de su usuario: el respaldo sí se usó.
        $this->assertGreaterThanOrEqual(24, $broken);
        // Tres usuarios, dos claves cada uno.
        $this->assertCount(6, array_unique(array_merge(...array_values($expected))));
    }
    /**
     * Una conversación del usuario, que antes configura dos claves de IA: una de un proveedor caído y,
     * de respaldo, una que responde.
     */
    private function conversationOf(Tenant $tenant, User $user): Conversation
    {
        app(TenantContext::class)->set($tenant);
        $this->brokenKeys[$user->id] = "caida-de-{$user->id}-".str_repeat('x', 20);
        AiKey::forceCreate(['tenant_id' => $tenant->id, 'user_id' => $user->id, 'proveedor' => 'anthropic', 'etiqueta' => 'Caida', 'clave' => $this->brokenKeys[$user->id]]);
        $this->keys[$user->id] = "clave-de-{$user->id}-".str_repeat('x', 20);
        $this->giveAiKey($user, $this->keys[$user->id]);

        return Conversation::factory()->for($tenant)->for($user)->create();
    }
    /** Un plan de etapas independientes en la conversación, ya aprobado y encolado. */
    private function createPlan(Conversation $conversation, string $name, int $stages): ExecutionPlan
    {
        $tenant = Tenant::query()->findOrFail($conversation->tenant_id);
        app(TenantContext::class)->set($tenant);
        $context = RunContext::for($conversation);
        $definition = ['pipelineId' => $name, 'stages' => array_map(fn (int $stage) => [
            'id' => "e{$stage}", 'prompt' => "Trabajo {$tenant->slug}-{$name}-{$stage}", 'agent' => 'coder',
            'repository' => 'api', 'dependsOn' => [], 'paths' => ['src/'],
        ], range(1, $stages))];
        $validation = app(PlanValidator::class)->validate($definition, app(PlanCatalog::class)->for($context->tenantId, $context->userId));
        $plan = app(PlanRegistry::class)->register($definition, $validation, $context);
        app(PlanExecution::class)->start($plan);

        return $plan;
    }
    /** El seeder no da permisos en "otro": su usuario recibe el agente coder y el repo api. */
    private function grantCoderOnApi(Tenant $tenant): User
    {
        app(TenantContext::class)->set($tenant);
        $user = User::query()->where('email', 'otro@example.com')->firstOrFail();
        UserPermission::create(['user_id' => $user->id, 'agente_id' => Agent::factory()->for($tenant)->create(['slug' => 'coder'])->id]);
        UserPermission::create(['user_id' => $user->id, 'repositorio_id' => Repository::factory()->for($tenant)->create(['slug' => 'api'])->id, 'nivel' => 'escribir']);

        return $user;
    }
    /**
     * Workers como los de Horizon, cada uno con su servidor falso (`php -S` atiende una petición a la vez).
     *
     * @return list<Process>
     */
    private function startWorkers(int $count): array
    {
        $workers = [];
        foreach (range(1, $count) as $ignored) {
            $port = self::freePort();
            $this->start(['php', '-S', "127.0.0.1:{$port}", base_path('tests/Support/fake-anthropic.php')], [
                'FAKE_ANTHROPIC_DELAY' => (string) self::MODEL_SECONDS,
                'FAKE_ANTHROPIC_LOG' => $this->log,
                'FAKE_ANTHROPIC_KEY_LOG' => $this->keyLog,
            ]);
            $workers[] = $this->start(['php', 'artisan', 'queue:work', 'redis', '--sleep=1', '--max-time=150', '--name=prueba-'.++$this->workers], [
                ...$this->env,
                'AGENT_BASE_URL' => "http://127.0.0.1:{$port}/v1",
            ]);
        }

        return $workers;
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
