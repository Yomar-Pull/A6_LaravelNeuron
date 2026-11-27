<?php

namespace Tests\Feature\Plans;

use App\Enums\StageStatus;
use App\Models\Conversation;
use App\Models\ExecutionPlan;
use App\Models\ExecutionStage;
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
 * Las etapas corren de verdad al mismo tiempo, no una detrás de otra: con workers reales (procesos
 * aparte) y un "modelo" local que tarda unos segundos en responder, se mide en la base que se
 * superponen. Un plan nuevo no espera a que termine el que ya corre.
 *
 * Sin llave ni red: los workers hablan con tests/Support/fake-anthropic.php. Usa una base SQLite en
 * archivo, porque los workers no ven la base en memoria del test.
 */
class ParallelWorkersTest extends TestCase
{
    private const MODEL_SECONDS = 4;
    private string $database;
    /** @var list<Process> */
    private array $processes = [];
    protected function setUp(): void
    {
        parent::setUp();
        $this->database = tempnam(sys_get_temp_dir(), 'a6-paralelo-').'.sqlite';
        touch($this->database);
        $env = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $this->database,
            'QUEUE_CONNECTION' => 'database',
            'CACHE_STORE' => 'array',
            'DB_QUEUE_RETRY_AFTER' => '660',
            // Reemplaza cualquier llave del .env: los workers solo hablan con el servidor falso.
            'ANTHROPIC_API_KEY' => 'clave-de-prueba',
        ];
        (new Process(['php', 'artisan', 'migrate:fresh', '--seed', '--force'], base_path(), $env))->mustRun();
        // Un servidor falso por worker: `php -S` atiende una petición a la vez, y con
        // PHP_CLI_SERVER_WORKERS sus hijos quedan huérfanos al detenerlo.
        foreach (range(1, 3) as $worker) {
            $port = self::freePort();
            $this->start(['php', '-S', "127.0.0.1:{$port}", base_path('tests/Support/fake-anthropic.php')], [
                'FAKE_ANTHROPIC_DELAY' => (string) self::MODEL_SECONDS,
            ]);
            $this->start(['php', 'artisan', 'queue:work', '--sleep=1', '--max-time=90', "--name=prueba-{$worker}"], [
                ...$env,
                'AGENT_BASE_URL' => "http://127.0.0.1:{$port}/v1",
            ]);
        }
        config(['database.connections.sqlite.database' => $this->database, 'queue.default' => 'database']);
        DB::purge('sqlite');
        app(TenantContext::class)->set(Tenant::query()->where('slug', 'yomar')->firstOrFail());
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
        parent::tearDown();
    }
    public function test_a_second_plan_runs_while_the_first_one_is_still_running(): void
    {
        $luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $conversation = Conversation::factory()->for($luis->tenant)->for($luis)->create();

        $this->startPlan($conversation, 'plan-a', ['a1' => 'api', 'a2' => 'web']);
        $this->waitUntil(fn () => ExecutionStage::query()->where('estado', StageStatus::Running)->exists());
        // El plan A sigue corriendo: B se lanza sin esperar a que termine.
        $this->assertSame(0, ExecutionStage::query()->where('estado', StageStatus::Completed)->count());
        $this->startPlan($conversation, 'plan-b', ['b1' => 'api']);

        $this->waitUntil(fn () => ExecutionStage::query()->where('estado', StageStatus::Completed)->count() === 3);

        $stages = ExecutionStage::query()->get()->keyBy('etapa_id');
        $lastStart = $stages->max(fn (ExecutionStage $stage) => $stage->iniciada_en->getTimestamp());
        $firstEnd = $stages->min(fn (ExecutionStage $stage) => $stage->terminada_en->getTimestamp());
        // Las tres empezaron antes de que terminara cualquiera: estuvieron corriendo a la vez.
        $this->assertLessThan($firstEnd, $lastStart);
        $this->assertSame('Hecho: Trabajo de b1', $stages['b1']->respuesta);
        $this->assertSame(['completado', 'completado'], ExecutionPlan::query()->orderBy('pipeline_id')->pluck('estado')->map->value->all());
    }
    /** @param  array<string, string>  $stages  etapa => repositorio, todas independientes */
    private function startPlan(Conversation $conversation, string $pipelineId, array $stages): void
    {
        $plan = ['pipelineId' => $pipelineId, 'stages' => array_map(fn (string $id, string $repository) => [
            'id' => $id, 'prompt' => "Trabajo de {$id}", 'agent' => 'coder', 'repository' => $repository, 'dependsOn' => [], 'paths' => ['src/'],
        ], array_keys($stages), $stages)];
        $context = RunContext::for($conversation);
        $validation = app(PlanValidator::class)->validate($plan, app(PlanCatalog::class)->for($context->tenantId, $context->userId));
        app(PlanExecution::class)->start(app(PlanRegistry::class)->register($plan, $validation, $context));
    }
    private function waitUntil(callable $condition, int $seconds = 30): void
    {
        $deadline = microtime(true) + $seconds;
        while (! $condition()) {
            if (microtime(true) > $deadline) {
                $this->fail('No pasó a tiempo. Workers: '.implode("\n", array_map(fn (Process $p) => $p->getErrorOutput().$p->getOutput(), $this->processes)));
            }
            usleep(200_000);
        }
    }
    /** @param  array<string, string>  $env */
    private function start(array $command, array $env): void
    {
        $process = new Process($command, base_path(), $env);
        $process->start();
        $this->processes[] = $process;
    }
    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }
}
