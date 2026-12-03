<?php

namespace Tests\Feature\Plans;

use App\Enums\StageStatus;
use App\Models\Conversation;
use App\Models\ExecutionPlan;
use App\Models\ExecutionStage;
use App\Models\Repository;
use App\Models\Role;
use App\Models\StageEvent;
use App\Models\User;
use App\Neuron\RunContext;
use App\Permissions\UserCatalog;
use App\Plans\PlanExecution;
use App\Plans\PlanRegistry;
use App\Plans\PlanValidator;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Las etapas corren de verdad al mismo tiempo, no una detrás de otra: con workers reales (procesos
 * aparte) y un "modelo" local que tarda unos segundos en responder, se mide en la base que se
 * superponen. Un plan nuevo no espera a que termine el que ya corre.
 *
 * Sin llave ni red: los workers hablan con tests/Support/fake-anthropic.php. Como en
 * producción, la cola es Redis: la base 9 y un prefijo propio.
 */
class ParallelWorkersTest extends TestCase
{
    use InteractsWithTenants;

    private const MODEL_SECONDS = 4;
    /** @var array<string, string> */
    private array $env;
    private string $log;
    /** @var list<Process> */
    private array $processes = [];
    protected function setUp(): void
    {
        parent::setUp();
        $prefix = 'a6-prueba-'.Str::lower(Str::random(8)).':';
        config([
            'queue.default' => 'redis',
            'cache.default' => 'redis',
            'database.redis.default.database' => 9,
            'database.redis.cache.database' => 9,
            'database.redis.options.prefix' => $prefix,
        ]);
        app('redis')->purge('default');
        app('redis')->purge('cache');
        $this->env = [
            'QUEUE_CONNECTION' => 'redis',
            'REDIS_DB' => '9',
            'REDIS_PREFIX' => $prefix,
            // El aviso de interrupción llega a los workers por el caché: el mismo Redis de prueba.
            'CACHE_STORE' => 'redis',
            'REDIS_CACHE_DB' => '9',
        ];
        $this->log = (string) tempnam(sys_get_temp_dir(), 'a6-modelo-');
        $this->seedAndEnterYomar();
    }
    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            $process->stop(2);
        }
        Redis::connection()->flushdb();
        unlink($this->log);
        parent::tearDown();
    }
    public function test_a_second_plan_runs_while_the_first_one_is_still_running(): void
    {
        $this->startWorkers(3);
        $luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->giveAiKey($luis);
        $conversation = Conversation::factory()->for($luis)->create();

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
    /**
     * Un solo worker y un modelo que escribe una palabra cada 3 s (12 s la respuesta entera): al
     * interrumpir el plan, la llamada se corta en la palabra siguiente y el worker toma la etapa de otro
     * plan sin esperar el resto. NeuronAI detiene entre un evento y otro del modelo, no mientras calla.
     */
    public function test_interrupting_a_plan_frees_its_worker_without_waiting_for_the_whole_answer(): void
    {
        $this->startWorkers(1, modelSeconds: 3, wordByWord: true);
        $luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->giveAiKey($luis);
        $conversation = Conversation::factory()->for($luis)->create();
        $interrupted = $this->startPlan($conversation, 'plan-a', ['a1' => 'api']);
        $this->waitUntil(fn () => ExecutionStage::query()->where('estado', StageStatus::Running)->exists());
        // Ya está esperando al modelo.
        sleep(1);

        app(PlanExecution::class)->cancel($interrupted);
        $this->startPlan($conversation, 'plan-b', ['b1' => 'api']);

        $this->waitUntil(fn () => ExecutionStage::query()->where('etapa_id', 'b1')->where('estado', StageStatus::Running)->exists(), 7);
        $stage = ExecutionStage::query()->where('etapa_id', 'a1')->firstOrFail();
        $this->assertSame([StageStatus::Cancelled, 1, null, null], [$stage->estado, $stage->intentos, $stage->respuesta, $stage->error]);
        // El corte no cuenta como un job fallido.
        $this->assertStringNotContainsString('FAIL', $this->workersOutput());
    }
    /**
     * Una etapa de 5 pasos de 2 s con una reserva de 4 s. La cola la vuelve a entregar cada 2 s: el otro
     * worker ve que sigue corriendo, porque cada paso renueva la reserva, y no la toca.
     */
    public function test_a_stage_longer_than_its_lease_runs_once_although_the_queue_delivers_it_again(): void
    {
        $this->startWorkers(2, modelSeconds: 2, toolSteps: 4, shortLease: true);
        $stage = $this->startStageWithTools();

        $this->waitUntil(fn () => $stage->refresh()->estado->isFinished());
        // También la entrega repetida que quedaba: llega con la etapa terminada y no hace nada.
        $this->waitUntil(fn () => Queue::connection('redis')->size() === 0);

        $this->assertGreaterThan(4, $stage->iniciada_en->diffInSeconds($stage->terminada_en));
        $this->assertSame([StageStatus::Completed, 1, 'Hecho: Trabajo de a1'], [$stage->refresh()->estado, $stage->intentos, $stage->respuesta]);
        // Cada paso se pidió al modelo una sola vez.
        $this->assertSame(['paso 1', 'paso 2', 'paso 3', 'paso 4', 'paso 5'], $this->modelCalls());
        $this->assertGreaterThan(2, substr_count($this->workersOutput(), 'RUNNING'), 'La cola tenía que entregarla más veces.');
        $this->assertStringNotContainsString('FAIL', $this->workersOutput());
    }
    /** El worker muere (SIGKILL) mientras espera el segundo paso: otro sigue desde ahí, sin repetir el primero. */
    public function test_another_worker_continues_the_stage_of_a_killed_one_from_its_last_saved_step(): void
    {
        $this->startWorkers(1, modelSeconds: 2, toolSteps: 2, shortLease: true);
        $killed = end($this->processes);
        $stage = $this->startStageWithTools();
        $this->waitUntil(fn () => $this->modelCalls() === ['paso 1', 'paso 2']);

        $killed->signal(SIGKILL);
        $this->startWorkers(1, modelSeconds: 2, toolSteps: 2, shortLease: true);

        $this->waitUntil(fn () => $stage->refresh()->estado->isFinished());
        $this->assertSame([StageStatus::Completed, 2, 'Hecho: Trabajo de a1'], [$stage->estado, $stage->intentos, $stage->respuesta]);
        $this->assertSame(['paso 1', 'paso 2', 'paso 2', 'paso 3'], $this->modelCalls());
        // La herramienta del primer paso tampoco se ejecutó otra vez.
        $this->assertSame(['phase', 'tool', 'tool', 'message'], StageEvent::query()->where('etapa_ejecucion_id', $stage->id)->orderBy('id')->pluck('tipo')->all());
        $this->assertStringNotContainsString('FAIL', $this->workersOutput());
    }
    /**
     * 12 personas, cada una con un plan de 4 tareas independientes: 48 etapas a la vez, en 48 workers.
     * Pesada (96 procesos unos segundos), así que solo corre con PRUEBA_ESCALA=1.
     */
    public function test_twelve_people_with_four_parallel_tasks_each_run_at_the_same_time(): void
    {
        if (getenv('PRUEBA_ESCALA') !== '1') {
            $this->markTestSkipped('Prueba de escala: córrela con PRUEBA_ESCALA=1.');
        }
        $people = 12;
        $tasks = 4;
        $this->startWorkers($people * $tasks);
        $dev = Role::query()->where('name', 'dev')->firstOrFail();
        $startedAt = microtime(true);
        foreach (range(1, $people) as $person) {
            $user = User::factory()->create();
            $user->roles()->attach($dev);
            $this->giveAiKey($user);
            $conversation = Conversation::factory()->for($user)->create();
            $this->startPlan($conversation, "plan-{$person}", array_fill_keys(array_map(fn ($task) => "p{$person}-t{$task}", range(1, $tasks)), 'api'));
        }

        $this->waitUntil(fn () => ExecutionStage::query()->where('estado', StageStatus::Completed)->count() === $people * $tasks, 90);

        $stages = ExecutionStage::query()->get();
        $lastStart = $stages->max(fn (ExecutionStage $stage) => $stage->iniciada_en->getTimestamp());
        $firstEnd = $stages->min(fn (ExecutionStage $stage) => $stage->terminada_en->getTimestamp());
        fwrite(STDERR, sprintf("\n%d etapas de %d personas en %.1f s; cada una tarda %d s; todas empezaron antes de que terminara la primera: %s\n",
            $stages->count(), $people, microtime(true) - $startedAt, self::MODEL_SECONDS, $lastStart < $firstEnd ? 'sí' : 'no'));
        $this->assertLessThan($firstEnd, $lastStart);
        $this->assertSame($people, ExecutionPlan::query()->where('estado', 'completado')->count());
    }
    /**
     * Cada worker con su propio servidor falso: `php -S` atiende una petición a la vez, y con
     * PHP_CLI_SERVER_WORKERS sus hijos quedan huérfanos al detenerlo.
     */
    private function startWorkers(int $count, int $modelSeconds = self::MODEL_SECONDS, bool $wordByWord = false, int $toolSteps = 0, bool $shortLease = false): void
    {
        foreach (range(1, $count) as $worker) {
            $port = self::freePort();
            $this->start(['php', '-S', "127.0.0.1:{$port}", base_path('tests/Support/fake-anthropic.php')], [
                'FAKE_ANTHROPIC_DELAY' => (string) $modelSeconds,
                'FAKE_ANTHROPIC_LOG' => $this->log,
                ...($wordByWord ? ['FAKE_ANTHROPIC_WORDS' => '1'] : []),
                ...($toolSteps > 0 ? ['FAKE_ANTHROPIC_TOOL_STEPS' => (string) $toolSteps] : []),
            ]);
            $this->start(['php', 'artisan', 'queue:work', 'redis', '--sleep=1', '--max-time=120', "--name=prueba-{$worker}"], [
                ...$this->env,
                'AGENT_BASE_URL' => "http://127.0.0.1:{$port}/v1",
                // Un comando no puede durar tanto como la reserva.
                ...($shortLease ? ['AGENT_LEASE_SECONDS' => '4', 'REDIS_QUEUE_RETRY_AFTER' => '2', 'AGENT_COMMAND_TIMEOUT' => '1'] : []),
            ]);
        }
    }
    /** Una etapa cuyo modelo usa herramientas: el repositorio tiene que estar en el disco. */
    private function startStageWithTools(): ExecutionStage
    {
        Repository::query()->where('slug', 'api')->update(['ruta_raiz' => base_path('docker')]);
        $luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->giveAiKey($luis);

        return $this->startPlan(Conversation::factory()->for($luis)->create(), 'plan-a', ['a1' => 'api'])->stages()->sole();
    }
    /** @return list<string> */
    private function modelCalls(): array
    {
        return file($this->log, FILE_IGNORE_NEW_LINES);
    }
    private function workersOutput(): string
    {
        return implode('', array_map(fn (Process $process) => $process->getOutput(), $this->processes));
    }
    /** @param  array<string, string>  $stages  etapa => repositorio, todas independientes */
    private function startPlan(Conversation $conversation, string $pipelineId, array $stages): ExecutionPlan
    {
        $plan = ['pipelineId' => $pipelineId, 'stages' => array_map(fn (string $id, string $repository) => [
            'id' => $id, 'prompt' => "Trabajo de {$id}", 'agent' => 'coder', 'repository' => $repository, 'dependsOn' => [], 'paths' => ['src/'],
        ], array_keys($stages), $stages)];
        $context = RunContext::for($conversation);
        $validation = app(PlanValidator::class)->validate($plan, app(UserCatalog::class)->for($context->userId));
        $record = app(PlanRegistry::class)->register($plan, $validation, $context);
        app(PlanExecution::class)->start($record);

        return $record;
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
