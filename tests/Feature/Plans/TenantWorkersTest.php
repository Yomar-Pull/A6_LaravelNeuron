<?php

namespace Tests\Feature\Plans;

use App\Enums\PlanProposalStatus;
use App\Enums\StageStatus;
use App\Models\Agent;
use App\Models\AgentMessage;
use App\Models\AgentRun;
use App\Models\AiKey;
use App\Models\Conversation;
use App\Models\ExecutionPlan;
use App\Models\ExecutionStage;
use App\Models\PlanProposal;
use App\Models\Repository;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Neuron\RunContext;
use App\Neuron\StopSignal;
use App\Permissions\PermissionCatalog;
use App\Permissions\UserCatalog;
use App\Plans\PlanExecution;
use App\Plans\PlanRegistry;
use App\Plans\PlanValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;
use Throwable;

/**
 * Las etapas en workers reales sobre Redis, como los de Horizon (`queue:work redis`): varias a la vez,
 * cada una en su proceso.
 *
 * Necesita Redis (`docker compose run --rm app php artisan test`); sin él se salta. Usa la base 9 de
 * Redis y un prefijo propio. El modelo es
 * tests/Support/fake-anthropic.php, uno por worker: sin llave ni red.
 */
class TenantWorkersTest extends TestCase
{
    use InteractsWithTenants;

    private const MODEL_SECONDS = 2;
    private string $log;
    private string $keyLog;
    /** @var array<string, string> la clave con la que debe llamar cada etapa */
    private array $keys = [];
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
            // El gestor de Redis lee su configuración una sola vez, al crearse.
            'database.redis.cache.database' => 9,
            'database.redis.options.prefix' => $prefix,
        ]);
        app('redis')->purge('default');
        try {
            Redis::connection()->ping();
        } catch (Throwable) {
            $this->markTestSkipped('Necesita Redis: docker compose run --rm app php artisan test');
        }
        $this->log = tempnam(sys_get_temp_dir(), 'a6-workers-llamadas-');
        $this->keyLog = tempnam(sys_get_temp_dir(), 'a6-workers-claves-');
        $this->env = [
            'QUEUE_CONNECTION' => 'redis',
            'REDIS_DB' => '9',
            'REDIS_PREFIX' => $prefix,
            'CACHE_STORE' => 'array',
            // Corto para la prueba: la etapa del worker muerto vuelve a la cola y su lease vence en segundos.
            'AGENT_LEASE_SECONDS' => '5',
            // Un comando no puede durar tanto como la reserva de su etapa.
            'AGENT_COMMAND_TIMEOUT' => '2',
            'REDIS_QUEUE_RETRY_AFTER' => '8',
        ];
        $this->seed();
    }
    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            $process->stop(2);
        }
        if (isset($this->log)) {
            Redis::connection()->flushdb();
            @unlink($this->log);
            @unlink($this->keyLog);
        }
        parent::tearDown();
    }
    public function test_stages_of_two_tenants_finish_after_a_killed_worker_without_repeating_calls(): void
    {
        $this->giveCoderOnApiInOtherTenant();
        foreach (range(1, 2) as $plan) {
            $this->createPlan('yomar', 'luis@example.com', "luis-{$plan}", 4);
            $this->createPlan('yomar', 'demo@example.com', "demo-{$plan}", 4);
            $this->createPlan('otro-tenant', 'otro@example.com', "otro-{$plan}", 4);
        }
        $this->assertSame(24, $this->countAll(fn () => ExecutionStage::query()->count()));

        $workers = $this->startWorkers(4);
        // Algunas etapas terminadas y otras a mitad: ahí se mata un worker, sin aviso, y entra otro.
        $this->waitUntil(fn () => $this->countStages(StageStatus::Completed) >= 4 && $this->countStages(StageStatus::Running) > 0);
        $workers[0]->signal(SIGKILL);
        $completedBeforeKill = $this->inEachTenant(fn () => ExecutionStage::query()->where('estado', StageStatus::Completed)->pluck('prompt')->all());
        $this->startWorkers(1);
        $this->waitUntil(fn () => $this->countStages(StageStatus::Completed) === 24, 120);

        $calls = array_count_values(array_filter(explode("\n", (string) file_get_contents($this->log))));
        // Lo que ya había terminado no se vuelve a pedir al modelo; a lo sumo se repite lo que estaba a mitad.
        foreach (array_merge(...array_values($completedBeforeKill)) as $prompt) {
            $this->assertSame(1, $calls[$prompt]);
        }
        $this->assertLessThanOrEqual(24 + 1, array_sum($calls));
        $this->inEachTenant(function (string $tenant) {
            foreach (ExecutionStage::query()->get() as $stage) {
                // Cada respuesta llegó a su etapa, sin duplicar mensajes, en la base de su empresa.
                $this->assertStringStartsWith("Trabajo {$tenant}-", $stage->prompt);
                $this->assertSame("Hecho: {$stage->prompt}", $stage->respuesta);
                $this->assertSame(['user', 'assistant'], AgentMessage::query()->where('thread_id', $stage->id)->orderBy('id')->pluck('role')->all());
            }
        });
        $this->assertSame(6, $this->countAll(fn () => ExecutionPlan::query()->where('estado', 'completado')->count()));
        $this->assertEachCallUsedTheKeyOfItsUser();
    }
    /**
     * Tres planes de dos empresas corren a la vez, cada etapa en su worker. Al interrumpir uno, sus etapas se
     * cortan mientras las de los otros dos siguen, y esos terminan como si nada.
     */
    public function test_interrupting_a_plan_does_not_touch_the_plans_of_other_users_and_tenants_running_at_the_same_time(): void
    {
        $this->shareCacheWithWorkers();
        $this->giveCoderOnApiInOtherTenant();
        $interrupted = $this->createPlan('yomar', 'luis@example.com', 'luis', 2);
        $this->createPlan('yomar', 'demo@example.com', 'demo', 2);
        $this->createPlan('otro-tenant', 'otro@example.com', 'otro', 2);
        $this->startWorkers(6, wordByWord: true);
        $this->waitUntil(fn () => $this->countStages(StageStatus::Running) === 6 && count($this->modelCalls()) === 6);
        $yomar = Tenant::query()->findOrFail('yomar');

        $yomar->run(fn () => app(PlanExecution::class)->cancel(ExecutionPlan::query()->findOrFail($interrupted)));

        // Las etapas interrumpidas sueltan su ejecución mientras las otras cuatro siguen corriendo.
        $this->waitUntil(fn () => $yomar->run(fn () => AgentRun::query()->distinct()->count('partition')) === 2);
        $this->assertSame(4, $this->countStages(StageStatus::Running));
        $this->waitUntil(fn () => $this->countStages(StageStatus::Running) === 0);
        $yomar->run(function () use ($interrupted) {
            foreach (ExecutionStage::query()->where('plan_id', $interrupted)->get() as $stage) {
                $this->assertSame([StageStatus::Cancelled, 1, null, null], [$stage->estado, $stage->intentos, $stage->respuesta, $stage->error]);
            }
        });
        $others = $this->inEachTenant(fn () => ExecutionStage::query()->whereNot('plan_id', $interrupted)->get()->all());
        $this->assertSame([2, 2], [count($others['yomar']), count($others['otro-tenant'])]);
        foreach (array_merge(...array_values($others)) as $stage) {
            $this->assertSame([StageStatus::Completed, 1, "Hecho: {$stage->prompt}"], [$stage->estado, $stage->intentos, $stage->respuesta]);
        }
        $this->assertSame(
            ['yomar' => ['cancelado', 'completado'], 'otro-tenant' => ['completado']],
            $this->inEachTenant(fn () => ExecutionPlan::query()->orderBy('estado')->pluck('estado')->map->value->all()),
        );
        // Ninguna etapa llamó dos veces al modelo, y el pedido de detener no se ve desde la otra empresa.
        $this->assertSame(6, count($this->modelCalls()));
        $this->assertSame(['yomar' => true, 'otro-tenant' => false], $this->inEachTenant(fn () => StopSignal::requested($interrupted)));
    }
    /**
     * Cuatro personas de dos empresas con un plan cada una, corriendo a la vez. Mientras corren, cada una
     * pide con su token, como el frontend, lo de las otras tres: su plan, la actividad de su etapa y su
     * conversación. Solo llega a lo suyo. (El canal de tiempo real lo prueba UserChannelTest: sin servidor de
     * websockets, /broadcasting/auth no evalúa la regla del canal.) Cada etapa lista solo los archivos del
     * repositorio de su empresa y llama al modelo con la clave de su dueño.
     */
    public function test_four_users_of_two_tenants_running_plans_at_once_only_reach_what_is_theirs(): void
    {
        $people = ['luis@example.com' => 'yomar', 'demo@example.com' => 'yomar', 'otro@example.com' => 'otro-tenant', 'otra@example.com' => 'otro-tenant'];
        $this->giveCoderOnApiInOtherTenant('otro@example.com', 'otra@example.com');
        // El repositorio `api` de cada empresa tiene un archivo que solo existe en ella.
        $this->inEachTenant(function (string $tenant) {
            $repository = $this->repositoriesFolder($tenant);
            File::makeDirectory("{$repository}/src");
            File::put("{$repository}/src/solo-de-{$tenant}.txt", $tenant);
            Repository::query()->where('slug', 'api')->update(['ruta_raiz' => $repository]);
        });
        $plans = [];
        foreach ($people as $email => $tenant) {
            $id = $this->createPlan($tenant, $email, Str::before($email, '@'), 1);
            // En la API, el plan es el que el agente propuso y el usuario aprobó.
            $plans[$email] = Tenant::query()->findOrFail($tenant)->run(function () use ($id) {
                $execution = ExecutionPlan::query()->with(['stages', 'conversation'])->findOrFail($id);
                $proposal = PlanProposal::factory()->for($execution->conversation)->create(['pipeline_id' => $execution->pipeline_id, 'plan' => $execution->plan]);
                $proposal->forceFill(['estado' => PlanProposalStatus::Approved, 'decidido_en' => now()])->save();

                return [$proposal->id, $execution];
            });
        }
        $this->startWorkers(4, toolSteps: 1, env: ['FAKE_ANTHROPIC_TOOL_INPUT' => '{"ruta":"src/"}']);
        $api = $this->startApi();
        $this->waitUntil(fn () => $this->countStages(StageStatus::Running) === 4);

        $tokens = array_map(fn (string $tenant) => null, $people);
        foreach ($people as $email => $tenant) {
            $tokens[$email] = Http::withHeaders(['X-Tenant' => $tenant])->post("{$api}/auth/login", ['email' => $email, 'password' => 'password'])->throw()->json('token');
        }
        foreach ($people as $who => $tenant) {
            foreach ($plans as $owner => [$proposal, $plan]) {
                // Lo de la otra empresa se pide en ella: su token no vale ahí. En la suya, lo ajeno no existe.
                $expected = match (true) {
                    $owner === $who => [200, 200, 200],
                    $people[$owner] === $tenant => [404, 404, 404],
                    default => [401, 401, 401],
                };
                $request = Http::withHeaders(['X-Tenant' => $people[$owner]])->withToken($tokens[$who])->acceptJson();
                $this->assertSame($expected, [
                    $request->get("{$api}/plans/{$proposal}")->status(),
                    $request->get("{$api}/plans/{$proposal}/events")->status(),
                    $request->get("{$api}/conversations/{$plan->conversacion_id}/messages")->status(),
                ], "{$who} pidiendo lo de {$owner}");
            }
        }
        $this->waitUntil(fn () => $this->countStages(StageStatus::Completed) === 4);

        foreach ($plans as $owner => [, $plan]) {
            $listed = Tenant::query()->findOrFail($people[$owner])->run(fn () => json_encode(AgentMessage::query()->where('thread_id', $plan->stages->sole()->id)->pluck('meta')));
            $other = $people[$owner] === 'yomar' ? 'otro-tenant' : 'yomar';
            $this->assertStringContainsString("solo-de-{$people[$owner]}.txt", $listed, "La etapa de {$owner} no listó su repositorio.");
            $this->assertStringNotContainsString("solo-de-{$other}.txt", $listed, "La etapa de {$owner} vio el repositorio de la otra empresa.");
        }
        $this->assertEachCallUsedTheKeyOfItsUser(stages: 4, users: 4);
    }

    /** Sin la clave de IA de quien pidió el plan, el job falla en su empresa y se anota en la base central. */
    public function test_a_failed_job_fails_its_plan_in_its_tenant_and_is_recorded_in_the_central_database(): void
    {
        $this->giveCoderOnApiInOtherTenant();
        $this->createPlan('otro-tenant', 'otro@example.com', 'sin-clave', 1);
        Tenant::query()->findOrFail('otro-tenant')->run(fn () => AiKey::query()->delete());

        $this->startWorkers(1);
        $this->waitUntil(fn () => DB::table('failed_jobs')->exists());

        $this->assertSame('otro-tenant', json_decode(DB::table('failed_jobs')->sole()->payload, true)['tenant_id']);
        $this->assertSame(
            ['yomar' => [], 'otro-tenant' => ['fallido']],
            $this->inEachTenant(fn () => ExecutionPlan::query()->pluck('estado')->map->value->all()),
        );
        DB::table('failed_jobs')->delete();
    }
    /** Cada llamada al modelo llegó con la clave de quien pidió el plan de esa etapa, nunca con otra. */
    private function assertEachCallUsedTheKeyOfItsUser(int $stages = 24, int $users = 3): void
    {
        $calls = array_filter(explode("\n", (string) file_get_contents($this->keyLog)));
        // Cada etapa prueba su clave caída y después la buena.
        $this->assertGreaterThanOrEqual(2 * $stages, count($calls));
        $broken = 0;
        foreach ($calls as $call) {
            [$prompt, $key] = explode("\t", $call);
            $broken += (int) ($key === "caida-{$this->keys[$prompt]}");
            $this->assertContains($key, [$this->keys[$prompt], "caida-{$this->keys[$prompt]}"], "La etapa \"{$prompt}\" llamó al modelo con la clave de otro usuario.");
        }
        $this->assertGreaterThanOrEqual($stages, $broken);
        $this->assertCount($users, array_unique($this->keys));
    }
    /** Un plan de etapas independientes del usuario, que llama al modelo con su propia clave, ya aprobado y encolado. */
    private function createPlan(string $tenant, string $email, string $name, int $stages): string
    {
        return Tenant::query()->findOrFail($tenant)->run(function () use ($tenant, $email, $name, $stages) {
            $user = User::query()->where('email', $email)->firstOrFail();
            $key = "clave-de-{$tenant}-{$email}-".str_repeat('x', 20);
            if (! AiKey::query()->where('user_id', $user->id)->exists()) {
                // Primero la de un proveedor caído (503): el agente pasa a la buena, del mismo usuario.
                AiKey::forceCreate(['user_id' => $user->id, 'proveedor' => 'anthropic', 'etiqueta' => 'Caida', 'clave' => "caida-{$key}"]);
                $this->giveAiKey($user, $key);
            }
            $context = RunContext::for(Conversation::factory()->for($user)->create());
            $definition = ['pipelineId' => $name, 'stages' => array_map(fn (int $stage) => [
                'id' => "e{$stage}", 'prompt' => "Trabajo {$tenant}-{$name}-{$stage}", 'agent' => 'coder',
                'repository' => 'api', 'dependsOn' => [], 'paths' => ['src/'],
            ], range(1, $stages))];
            foreach ($definition['stages'] as $stage) {
                $this->keys[$stage['prompt']] = $key;
            }
            $validation = app(PlanValidator::class)->validate($definition, app(UserCatalog::class)->for($context->userId));
            $plan = app(PlanRegistry::class)->register($definition, $validation, $context);
            app(PlanExecution::class)->start($plan);

            return $plan->id;
        });
    }
    /** El seeder no da permisos en "otro-tenant": sus usuarios (los que falten se crean) reciben el agente coder y el repo api. */
    private function giveCoderOnApiInOtherTenant(string ...$emails): void
    {
        Tenant::query()->findOrFail('otro-tenant')->run(function () use ($emails) {
            $role = Role::factory()->create()->allow(...array_keys(PermissionCatalog::PERMISSIONS));
            $role->agents()->attach(Agent::factory()->create(['slug' => 'coder']));
            $repository = Repository::factory()->create(['slug' => 'api']);
            foreach ($emails ?: ['otro@example.com'] as $email) {
                $user = User::query()->firstWhere('email', $email) ?? User::factory()->create(['email' => $email]);
                $user->repositories()->attach($repository, ['role_id' => $role->id]);
            }
        });
    }
    /**
     * @param  callable(string): mixed  $callback
     * @return array<string, mixed> lo que devolvió en cada empresa
     */
    private function inEachTenant(callable $callback): array
    {
        return collect(['yomar', 'otro-tenant'])
            ->mapWithKeys(fn (string $id) => [$id => Tenant::query()->findOrFail($id)->run(fn () => $callback($id))])
            ->all();
    }
    /** @param  callable(): int  $count */
    private function countAll(callable $count): int
    {
        return array_sum($this->inEachTenant($count));
    }
    /**
     * Workers como los de Horizon, cada uno con su servidor falso (`php -S` atiende una petición a la vez).
     *
     * @param  array<string, string>  $env  más variables para el servidor falso
     * @return list<Process>
     */
    private function startWorkers(int $count, bool $wordByWord = false, int $toolSteps = 0, array $env = []): array
    {
        $workers = [];
        foreach (range(1, $count) as $ignored) {
            $port = self::freePort();
            $this->start(['php', '-S', "127.0.0.1:{$port}", base_path('tests/Support/fake-anthropic.php')], [
                'FAKE_ANTHROPIC_DELAY' => (string) self::MODEL_SECONDS,
                'FAKE_ANTHROPIC_LOG' => $this->log,
                'FAKE_ANTHROPIC_KEY_LOG' => $this->keyLog,
                ...($wordByWord ? ['FAKE_ANTHROPIC_WORDS' => '1'] : []),
                ...($toolSteps > 0 ? ['FAKE_ANTHROPIC_TOOL_STEPS' => (string) $toolSteps] : []),
                ...$env,
            ]);
            $workers[] = $this->start(['php', 'artisan', 'queue:work', 'redis', '--sleep=1', '--max-time=150', '--name=prueba-'.++$this->workers], [
                ...$this->env,
                'AGENT_BASE_URL' => "http://127.0.0.1:{$port}/v1",
            ]);
        }

        return $workers;
    }
    /** La API, como `php artisan serve`, para pedirle con tokens de verdad. @return string su URL */
    private function startApi(): string
    {
        $port = self::freePort();
        $this->start(['php', '-S', "127.0.0.1:{$port}", base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')], $this->env, public_path());
        $this->waitUntil(fn () => rescue(fn () => Http::withHeaders(['X-Tenant' => 'yomar'])->get("http://127.0.0.1:{$port}/api/conversations")->unauthorized(), false, false));

        return "http://127.0.0.1:{$port}/api";
    }

    /** El pedido de detener llega a los workers por el caché: el mismo Redis de prueba. */
    private function shareCacheWithWorkers(): void
    {
        config(['cache.default' => 'redis']);
        $this->env = [...$this->env, 'CACHE_STORE' => 'redis', 'REDIS_CACHE_DB' => '9', 'AGENT_LEASE_SECONDS' => '60', 'REDIS_QUEUE_RETRY_AFTER' => '90'];
    }
    /** @return list<string> la tarea de cada llamada que respondió el modelo */
    private function modelCalls(): array
    {
        return file($this->log, FILE_IGNORE_NEW_LINES);
    }
    private function countStages(StageStatus $status): int
    {
        return $this->countAll(fn () => ExecutionStage::query()->where('estado', $status)->count());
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
    private function start(array $command, array $env, ?string $directory = null): Process
    {
        $process = new Process($command, $directory ?? base_path(), $env);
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
