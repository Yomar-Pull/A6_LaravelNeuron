<?php

namespace Tests\Feature\Plans;

use App\Enums\PlanStatus;
use App\Enums\StageStatus;
use App\Models\AiKey;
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
use Illuminate\Support\Facades\File;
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
    private ?string $folder = null;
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
        if ($this->folder !== null) {
            File::deleteDirectory($this->folder);
        }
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
     * El worker muere (SIGKILL) mientras corre un comando: otro sigue la etapa sin lanzarlo de nuevo. NeuronAI
     * no repite una herramienta que quedó a medias: le dice al modelo que no se sabe si se hizo.
     */
    public function test_a_worker_killed_in_the_middle_of_a_command_is_continued_by_another_without_running_it_again(): void
    {
        $folder = $this->slowGitAndItsRepositories();
        $env = [
            'PATH' => "{$folder}/bin:".getenv('PATH'),
            'FAKE_ANTHROPIC_TOOL' => 'ejecutar_comando',
            'FAKE_ANTHROPIC_TOOL_INPUT' => '{"comando":"git_status"}',
            // El `git` lento tarda 6 s: el límite del comando y la reserva tienen que ser mayores.
            'AGENT_LEASE_SECONDS' => '10',
            'REDIS_QUEUE_RETRY_AFTER' => '2',
            'AGENT_COMMAND_TIMEOUT' => '8',
        ];
        $this->startWorkers(1, modelSeconds: 1, toolSteps: 1, env: $env);
        $killed = end($this->processes);
        $luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->giveAiKey($luis);
        $stage = $this->startPlan(Conversation::factory()->for($luis)->create(), 'plan-a', ['a1' => 'api'])->stages()->sole();
        $this->waitUntil(fn () => file_exists("{$folder}/api.pid"));
        $command = file_get_contents("{$folder}/api.pid");

        $killed->signal(SIGKILL);
        $this->startWorkers(1, modelSeconds: 1, toolSteps: 1, env: $env);

        $this->waitUntil(fn () => $stage->refresh()->estado->isFinished());
        $this->assertSame([StageStatus::Completed, 2, 'Hecho: Trabajo de a1'], [$stage->estado, $stage->intentos, $stage->respuesta]);
        $this->assertSame(['paso 1', 'paso 2'], $this->modelCalls());
        // El comando se lanzó una sola vez, y el modelo supo que se cortó.
        $this->assertSame($command, file_get_contents("{$folder}/api.pid"));
        $tool = StageEvent::query()->where('etapa_ejecucion_id', $stage->id)->where('tipo', 'tool')->sole();
        $this->assertSame(['git_status', false], [$tool->detalle['message'], $tool->detalle['ok']]);
        $this->assertStringContainsString('interrupted', $tool->detalle['error']);
        $this->assertStringNotContainsString('FAIL', $this->workersOutput());
    }

    /**
     * Se cae todo (los workers mueren con SIGKILL) a mitad de la segunda etapa de un plan, con el proveedor
     * principal caído. Al volver: la etapa terminada no se repite, la otra sigue desde su último paso
     * guardado con la clave de respaldo, y el plan termina.
     */
    public function test_a_plan_survives_its_workers_dying_midway_with_the_main_provider_down(): void
    {
        Repository::query()->where('slug', 'api')->update(['ruta_raiz' => base_path('docker')]);
        $calls = (string) tempnam(sys_get_temp_dir(), 'a6-claves-');
        $env = ['FAKE_ANTHROPIC_KEY_LOG' => $calls, 'AGENT_LEASE_SECONDS' => '4', 'REDIS_QUEUE_RETRY_AFTER' => '2', 'AGENT_COMMAND_TIMEOUT' => '1'];
        $luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        // La primera clave es la principal: su proveedor está caído (503).
        AiKey::forceCreate(['user_id' => $luis->id, 'proveedor' => 'anthropic', 'etiqueta' => 'Caida', 'clave' => 'caida-de-luis-0000']);
        $this->giveAiKey($luis, 'respaldo-de-luis-0000');
        $this->startWorkers(2, modelSeconds: 2, toolSteps: 2, env: $env);
        $plan = $this->startPlan(Conversation::factory()->for($luis)->create(), 'plan-a', ['a1' => 'api', 'b1' => 'api'], ['b1' => ['a1']]);
        $answered = fn (string $stage): int => count(array_filter(file($calls, FILE_IGNORE_NEW_LINES), fn (string $line) => $line === "Trabajo de {$stage}\trespaldo-de-luis-0000"));
        // b1 ya hizo su primer paso y espera el segundo.
        $this->waitUntil(fn () => $answered('b1') === 2);

        foreach ($this->processes as $process) {
            $process->signal(SIGKILL);
        }
        $this->startWorkers(2, modelSeconds: 2, toolSteps: 2, env: $env);

        $this->waitUntil(fn () => $plan->refresh()->estado === PlanStatus::Completed);
        [$first, $second] = [$plan->stages()->where('etapa_id', 'a1')->sole(), $plan->stages()->where('etapa_id', 'b1')->sole()];
        $this->assertSame([StageStatus::Completed, 1], [$first->estado, $first->intentos]);
        $this->assertSame([StageStatus::Completed, 2, 'Hecho: Trabajo de b1'], [$second->estado, $second->intentos, $second->respuesta]);
        // a1 no se repitió (3 pasos); a b1 solo se le repitió el paso que se cortó (3 + 1).
        $this->assertSame([3, 4], [$answered('a1'), $answered('b1')]);
        // Sus dos herramientas corrieron una vez cada una, y el dueño ve que se usó la clave de respaldo.
        $events = StageEvent::query()->where('etapa_ejecucion_id', $second->id)->orderBy('id')->pluck('tipo');
        $this->assertSame(['phase', 'tool', 'tool', 'message'], $events->reject(fn (string $type) => $type === 'key_switch')->values()->all());
        $this->assertContains('key_switch', $events);
        // Cada llamada probó antes la principal caída y nunca respondió con otra clave que no fuera la de Luis.
        $this->assertSame(['caida-de-luis-0000', 'respaldo-de-luis-0000'], array_values(array_unique(array_map(fn (string $line) => explode("\t", $line)[1], file($calls, FILE_IGNORE_NEW_LINES)))));
        unlink($calls);
    }

    /**
     * Dos planes ejecutan un comando a la vez, cada uno en su worker. Al interrumpir uno, su comando muere y el
     * del otro llega hasta el final. `git` es un programa lento: los comandos de verdad terminan al instante.
     */
    public function test_interrupting_a_plan_kills_its_command_and_not_the_one_of_another_plan(): void
    {
        $folder = $this->slowGitAndItsRepositories();
        $this->startWorkers(2, modelSeconds: 1, toolSteps: 1, env: [
            'PATH' => "{$folder}/bin:".getenv('PATH'),
            'FAKE_ANTHROPIC_TOOL' => 'ejecutar_comando',
            'FAKE_ANTHROPIC_TOOL_INPUT' => '{"comando":"git_status"}',
        ]);
        $luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->giveAiKey($luis);
        $interrupted = $this->startPlan(Conversation::factory()->for($luis)->create(), 'plan-a', ['a1' => 'api']);
        $other = $this->startPlan(Conversation::factory()->for($luis)->create(), 'plan-b', ['b1' => 'web']);
        $this->waitUntil(fn () => file_exists("{$folder}/api.pid") && file_exists("{$folder}/web.pid"));
        $pid = fn (string $repository): int => (int) file_get_contents("{$folder}/{$repository}.pid");

        app(PlanExecution::class)->cancel($interrupted);

        $this->waitUntil(fn () => ! posix_kill($pid('api'), 0), 4);
        $this->assertTrue(posix_kill($pid('web'), 0), 'El comando del otro plan tenía que seguir corriendo.');
        $this->waitUntil(fn () => $other->stages()->sole()->estado->isFinished());
        $stage = $interrupted->stages()->sole();
        $this->assertSame([StageStatus::Cancelled, 1, null, null], [$stage->estado, $stage->intentos, $stage->respuesta, $stage->error]);
        $stage = $other->stages()->sole();
        $this->assertSame([StageStatus::Completed, 1, 'Hecho: Trabajo de b1'], [$stage->estado, $stage->intentos, $stage->respuesta]);
        $this->assertSame([false, true], [file_exists("{$folder}/api.fin"), file_exists("{$folder}/web.fin")]);
        // El modelo del plan interrumpido no recibió el resultado de su comando.
        $calls = $this->modelCalls();
        sort($calls);
        $this->assertSame(['paso 1', 'paso 1', 'paso 2'], $calls);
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
     *
     * @param  array<string, string>  $env  más variables para el worker y su servidor
     */
    private function startWorkers(int $count, int $modelSeconds = self::MODEL_SECONDS, bool $wordByWord = false, int $toolSteps = 0, bool $shortLease = false, array $env = []): void
    {
        foreach (range(1, $count) as $worker) {
            $port = self::freePort();
            $this->start(['php', '-S', "127.0.0.1:{$port}", base_path('tests/Support/fake-anthropic.php')], [
                'FAKE_ANTHROPIC_DELAY' => (string) $modelSeconds,
                'FAKE_ANTHROPIC_LOG' => $this->log,
                ...($wordByWord ? ['FAKE_ANTHROPIC_WORDS' => '1'] : []),
                ...($toolSteps > 0 ? ['FAKE_ANTHROPIC_TOOL_STEPS' => (string) $toolSteps] : []),
                ...$env,
            ]);
            $this->start(['php', 'artisan', 'queue:work', 'redis', '--sleep=1', '--max-time=120', "--name=prueba-{$worker}"], [
                ...$this->env,
                'AGENT_BASE_URL' => "http://127.0.0.1:{$port}/v1",
                // Un comando no puede durar tanto como la reserva.
                ...($shortLease ? ['AGENT_LEASE_SECONDS' => '4', 'REDIS_QUEUE_RETRY_AFTER' => '2', 'AGENT_COMMAND_TIMEOUT' => '1'] : []),
                ...$env,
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
    /** Un `git` que tarda 6 s y deja su pid y una marca al terminar, y los repositorios donde corre. */
    private function slowGitAndItsRepositories(): string
    {
        $this->folder = sys_get_temp_dir().'/a6-git-'.Str::lower(Str::random(8));
        File::makeDirectory("{$this->folder}/bin", recursive: true);
        foreach (['api', 'web'] as $repository) {
            File::makeDirectory("{$this->folder}/{$repository}/.git", recursive: true);
            File::makeDirectory("{$this->folder}/{$repository}/src");
            Repository::query()->where('slug', $repository)->update(['ruta_raiz' => "{$this->folder}/{$repository}"]);
        }
        // Las dos primeras son las preguntas de StageCommandTool antes de correr: es un repositorio y no tiene filtros.
        File::put("{$this->folder}/bin/git", <<<PHP
            #!/usr/bin/env php
            <?php
            if (in_array(\$argv[1], ['rev-parse', 'config'], true)) {
                exit(\$argv[1] === 'config' ? 1 : 0);
            }
            \$file = '{$this->folder}/'.basename(getcwd());
            file_put_contents("\$file.pid", getmypid());
            sleep(6);
            touch("\$file.fin");
            PHP);
        File::chmod("{$this->folder}/bin/git", 0755);

        return $this->folder;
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
    /**
     * @param  array<string, string>  $stages  etapa => repositorio
     * @param  array<string, list<string>>  $dependsOn  etapa => las que espera; sin ella, independiente
     */
    private function startPlan(Conversation $conversation, string $pipelineId, array $stages, array $dependsOn = []): ExecutionPlan
    {
        $plan = ['pipelineId' => $pipelineId, 'stages' => array_map(fn (string $id, string $repository) => [
            'id' => $id, 'prompt' => "Trabajo de {$id}", 'agent' => 'coder', 'repository' => $repository, 'dependsOn' => $dependsOn[$id] ?? [], 'paths' => ['src/'],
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
