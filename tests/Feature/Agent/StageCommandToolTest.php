<?php

namespace Tests\Feature\Agent;

use App\Enums\PlanStatus;
use App\Enums\StageStatus;
use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\Conversation;
use App\Models\ExecutionPlan;
use App\Models\ExecutionStage;
use App\Models\Repository;
use App\Models\Role;
use App\Models\StageEvent;
use App\Models\Tenant;
use App\Models\User;
use App\Neuron\RunContext;
use App\Neuron\Tools\StageCommandTool;
use App\Permissions\UserCatalog;
use App\Plans\PlanExecution;
use App\Plans\PlanRegistry;
use App\Plans\PlanValidator;
use Closure;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Process\FakeProcessDescription;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use LogicException;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Testing\RequestRecord;
use NeuronAI\Tools\ToolCall;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\ExecutableFinder;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * `ejecutar_comando` en una etapa (T17): Laravel decide el programa, los argumentos y la carpeta. La
 * etapa de los tests es del agente coder en el repo api, con la ruta `src/`; el repo es una carpeta
 * temporal con `src/app.php`, `docs/leeme.md` y `src/enlace`, un enlace a una carpeta fuera del repo.
 *
 * Con los datos del seeder, luis tiene el agente coder (por su rol) y el repo api.
 */
class StageCommandToolTest extends TestCase
{
    use InteractsWithTenants;
    private Tenant $tenant;
    private Conversation $conversation;
    /** La carpeta temporal: el repo y, a su lado, lo que queda fuera de él. */
    private string $base;
    /** La raíz real del repo, con los enlaces del sistema resueltos (en macOS, /var es /private/var). */
    private string $root;
    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->seedAndEnterYomar();
        $luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->giveAiKey($luis);
        $this->conversation = Conversation::factory()->for($luis)->create();

        $this->base = sys_get_temp_dir().'/a6-comandos-'.bin2hex(random_bytes(4));
        File::makeDirectory("{$this->base}/repo/src", recursive: true);
        File::makeDirectory("{$this->base}/repo/docs");
        File::makeDirectory("{$this->base}/fuera");
        File::put("{$this->base}/repo/src/app.php", "<?php\n");
        File::put("{$this->base}/repo/docs/leeme.md", "# Leeme\n");
        File::put("{$this->base}/fuera/secreto.txt", 'secreto');
        symlink("{$this->base}/fuera", "{$this->base}/repo/src/enlace");
        Process::path("{$this->base}/repo")->run(['git', 'init', '-q'])->throw();
        $this->root = (string) realpath("{$this->base}/repo");
        Repository::query()->where('slug', 'api')->update(['ruta_raiz' => "{$this->base}/repo"]);
    }
    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);
        parent::tearDown();
    }
    /** @return array<string, array{string, list<string>, string, list<string>, int}> */
    public static function allowedRequests(): array
    {
        $git = ['-c', 'core.fsmonitor=false', '-c', 'core.hooksPath=/dev/null', '--no-pager'];

        return [
            'git con una ruta, después de --' => ['git_diff', ['src/app.php'], 'git', [...$git, 'diff', '--no-color', '--no-ext-diff', '--no-textconv', '--ignore-submodules=all', '--', 'src/app.php'], 120],
            'una ruta escrita de otra forma' => ['git_diff', ['./src//app.php'], 'git', [...$git, 'diff', '--no-color', '--no-ext-diff', '--no-textconv', '--ignore-submodules=all', '--', 'src/app.php'], 120],
            'git sin rutas: las de la etapa' => ['git_status', [], 'git', [...$git, 'status', '--short', '--ignore-submodules=all', '--', 'src'], 120],
            'una opción permitida, con su propio límite' => ['con_opcion', ['--filter=UserTest', 'src'], 'php', ['revisar', '--filter=UserTest', 'src'], 300],
        ];
    }
    /**
     * @param  list<string>  $arguments
     * @param  list<string>  $expected  los argumentos después del programa
     */
    #[DataProvider('allowedRequests')]
    public function test_an_allowed_command_runs_without_a_shell_at_the_real_repository_root(string $command, array $arguments, string $program, array $expected, int $timeout): void
    {
        config(['agent.commands.allowed.con_opcion' => ['description' => 'Con opción.', 'program' => 'php', 'arguments' => ['revisar'],
            'options' => ['/^--filter=\w+$/'], 'paths' => true, 'agents' => ['coder'], 'timeout' => 300]]);
        $this->fakeProcesses("salida en {$this->root}/src");

        $model = $this->runStage([['comando' => $command, 'argumentos' => $arguments]]);

        $binary = $program === 'php' ? PHP_BINARY : (new ExecutableFinder)->find($program);
        Process::assertRan(fn (PendingProcess $process) => $process->command === [$binary, ...$expected]
            && $process->path === $this->root
            && $process->timeout === $timeout);
        // La salida no muestra dónde está el repo en el servidor (el proceso falso termina su salida en "\n").
        $this->assertSame([['comando' => $command, 'argumentos' => $arguments, 'codigo_salida' => 0, 'salida' => "salida en ./src\n", 'errores' => '']], self::results($model));
        $this->assertSame(StageStatus::Completed, ExecutionStage::query()->sole()->estado);
    }
    /** @return array<string, array{list<string>, string}> */
    public static function refusedArguments(): array
    {
        return [
            'una opción que no está en la lista' => [['--output=/tmp/salida'], 'ARGUMENTO_NO_AUTORIZADO'],
            'una opción corta' => [['-p'], 'ARGUMENTO_NO_AUTORIZADO'],
            'una ruta absoluta' => [['/etc/passwd'], 'RUTA_NO_AUTORIZADA'],
            'una ruta que sale del repositorio' => [['src/../../fuera/secreto.txt'], 'RUTA_NO_AUTORIZADA'],
            'una ruta fuera de las de la etapa' => [['docs/leeme.md'], 'RUTA_NO_AUTORIZADA'],
            'un enlace que apunta fuera del repositorio' => [['src/enlace/secreto.txt'], 'RUTA_NO_AUTORIZADA'],
            'una ruta que no existe' => [['src/no-existe.php'], 'RUTA_NO_EXISTE'],
            'una que no existe fuera de las de la etapa' => [['docs/no-existe.md'], 'RUTA_NO_AUTORIZADA'],
            'una que no existe detrás de un enlace hacia fuera' => [['src/enlace/no-existe.txt'], 'RUTA_NO_AUTORIZADA'],
            'otro comando encadenado' => [['src/app.php; rm -rf /'], 'RUTA_NO_EXISTE'],
        ];
    }
    /** @param  list<string>  $arguments */
    #[DataProvider('refusedArguments')]
    public function test_a_refused_argument_is_explained_to_the_model_and_nothing_runs(array $arguments, string $code): void
    {
        Process::fake();

        $model = $this->runStage([['comando' => 'git_diff', 'argumentos' => $arguments]]);

        $this->assertSame([false, $code], [self::results($model)[0]['ejecutado'], self::results($model)[0]['error']['code']]);
        Process::assertNothingRan();
        // El rechazo vuelve al modelo y la etapa sigue.
        $this->assertSame(StageStatus::Completed, ExecutionStage::query()->sole()->estado);
    }
    public function test_after_a_refused_request_the_corrected_one_runs(): void
    {
        $this->fakeProcesses();

        $model = $this->runStage([
            ['comando' => 'git_diff', 'argumentos' => ['docs/leeme.md']],
            ['comando' => 'git_diff', 'argumentos' => ['src/app.php']],
        ]);

        $results = self::results($model);
        $this->assertSame(['RUTA_NO_AUTORIZADA', 0], [$results[0]['error']['code'], $results[1]['codigo_salida']]);
        Process::assertRanTimes(fn (PendingProcess $process) => end($process->command) === 'src/app.php' && ! in_array('--name-only', $process->command, true), 1);
    }
    public function test_an_agent_is_offered_and_allowed_only_its_own_commands(): void
    {
        Process::fake();
        config(['agent.commands.allowed.solo_coder' => ['description' => 'Solo coder.', 'program' => 'php', 'arguments' => [], 'agents' => ['coder']]]);
        Role::query()->where('name', 'dev')->sole()->agents()->attach(Agent::query()->where('slug', 'revisor')->value('id'));

        $model = $this->runStage([['comando' => 'solo_coder']], agent: 'revisor');

        $model->assertSent(fn (RequestRecord $record) => self::offeredCommands($record) === ['git_status', 'git_diff', 'git_log']);
        // NeuronAI rechaza un valor fuera de la lista antes de llamar a la herramienta.
        $this->assertSame('Parameter "comando" must be one of "git_status", "git_diff", "git_log"; "solo_coder" given.', self::resultTexts($model)[0]);
        Process::assertNothingRan();
    }
    public function test_a_permission_revoked_once_the_stage_started_stops_it_without_running_the_command(): void
    {
        Process::fake();

        // luis tiene el agente coder por su rol: se le quita al rol cuando la etapa ya empezó.
        $model = $this->runStage([['comando' => 'git_status']], afterApproval: fn () => StageEvent::created(function (StageEvent $event) {
            if ($event->tipo === 'phase') {
                Agent::query()->where('slug', 'coder')->sole()->roles()->detach();
            }
        }));

        Process::assertNothingRan();
        $this->assertSame(StageStatus::Failed, ExecutionStage::query()->sole()->estado);
        $this->assertSame(PlanStatus::Failed, ExecutionPlan::query()->sole()->estado);
        // Sin reintentos: el modelo no se vuelve a llamar después del pedido rechazado.
        $model->assertCallCount(1);
    }
    public function test_without_the_repository_folder_on_this_server_nothing_runs(): void
    {
        Process::fake();
        Repository::query()->where('slug', 'api')->update(['ruta_raiz' => "{$this->base}/no-existe"]);

        $this->runStage([['comando' => 'git_status']]);

        $this->assertSame(StageStatus::Failed, ExecutionStage::query()->sole()->estado);
        Process::assertNothingRan();
    }
    public function test_git_without_paths_shows_only_the_paths_of_the_stage(): void
    {
        $model = $this->runStage([['comando' => 'git_status']]);

        $this->assertSame("?? src/\n", self::results($model)[0]['salida']);
    }
    public function test_stage_paths_that_do_not_exist_do_not_open_the_whole_repository(): void
    {
        Process::fake();
        File::deleteDirectory("{$this->base}/repo/src");

        $model = $this->runStage([['comando' => 'git_status']]);

        $this->assertSame('RUTA_NO_AUTORIZADA', self::results($model)[0]['error']['code']);
        Process::assertNothingRan();
    }
    /** @return array<string, array{bool}> */
    public static function missingRepositories(): array
    {
        return ['sin carpeta .git' => [false], 'con una carpeta .git vacía' => [true]];
    }
    #[DataProvider('missingRepositories')]
    public function test_git_never_uses_a_repository_above_the_root(bool $emptyGit): void
    {
        Process::path($this->base)->run(['git', 'init', '-q'])->throw();
        File::deleteDirectory("{$this->base}/repo/.git");
        if ($emptyGit) {
            File::makeDirectory("{$this->base}/repo/.git");
        }

        $model = $this->runStage([['comando' => 'git_status']]);

        $this->assertSame('REPOSITORIO_NO_SEGURO', self::results($model)[0]['error']['code']);
    }
    public function test_a_git_file_that_leads_to_another_repository_is_refused(): void
    {
        File::moveDirectory("{$this->base}/repo/.git", "{$this->base}/fuera/git");
        File::put("{$this->base}/repo/.git", "gitdir: {$this->base}/fuera/git\n");

        $model = $this->runStage([['comando' => 'git_status']]);

        $this->assertSame('REPOSITORIO_NO_SEGURO', self::results($model)[0]['error']['code']);
    }
    /** @return array<string, array{string}> */
    public static function borrowedHistories(): array
    {
        return [
            'commondir' => ['echo ../../fuera/.git > repo/.git/commondir'],
            'alternates' => ['echo "$PWD/fuera/.git/objects" > repo/.git/objects/info/alternates'],
            'un enlace dentro de .git' => ['rm -rf repo/.git/objects && ln -s "$PWD/fuera/.git/objects" repo/.git/objects'],
        ];
    }
    #[DataProvider('borrowedHistories')]
    public function test_a_repository_that_reads_the_history_of_another_is_refused(string $borrow): void
    {
        $shell = fn (string $command) => Process::path($this->base)->run(['sh', '-c', $command])->throw();
        $shell('cd fuera && git init -q && git add . && git -c user.name=t -c user.email=t@t commit -qm AJENO');
        $shell($borrow);

        $model = $this->runStage([['comando' => 'git_log']]);

        $this->assertSame('REPOSITORIO_NO_SEGURO', self::results($model)[0]['error']['code']);
    }
    public function test_a_diff_of_a_folder_leaves_out_protected_files_and_hard_links(): void
    {
        $this->commitAndChange(['src/app.php', 'src/.env', 'src/sub/server.key', 'src/con espacio[1].php', 'src/duro.php', 'docs/leeme.md']);
        File::delete("{$this->root}/src/duro.php");
        link("{$this->base}/fuera/secreto.txt", "{$this->root}/src/duro.php");

        $results = self::results($this->runStage([['comando' => 'git_diff'], ['comando' => 'git_diff', 'argumentos' => ['src']]]));

        foreach ($results as $result) {
            $this->assertStringContainsString('+nuevo src/app.php', $result['salida']);
            $this->assertStringContainsString('+nuevo src/con espacio[1].php', $result['salida']);
            $this->assertDoesNotMatchRegularExpression('/\.env|server\.key|duro|secreto|leeme/', $result['salida']);
            $this->assertSame(3, $result['archivos_protegidos_omitidos']);
        }
    }

    public function test_a_diff_with_only_protected_changes_shows_nothing(): void
    {
        $this->commitAndChange(['src/.env', 'docs/leeme.md']);

        $result = self::results($this->runStage([['comando' => 'git_diff']]))[0];

        $this->assertSame([0, '', 1], [$result['codigo_salida'], $result['salida'], $result['archivos_protegidos_omitidos']]);
    }

    public function test_a_diff_that_cannot_list_its_files_shows_no_content(): void
    {
        $this->commitAndChange(['src/app.php', 'src/.env']);
        File::put("{$this->root}/.git/index", 'roto');

        $result = self::results($this->runStage([['comando' => 'git_diff']]))[0];

        $this->assertNotSame(0, $result['codigo_salida']);
        $this->assertSame('', $result['salida']);
    }

    public function test_a_diff_of_more_files_than_fit_is_clipped(): void
    {
        config(['agent.commands.output_limit' => 40]);
        $this->commitAndChange(array_map(fn (int $n) => "src/archivo-{$n}.php", range(1, 30)));

        $result = self::results($this->runStage([['comando' => 'git_diff']]))[0];

        $this->assertSame(0, $result['codigo_salida']);
        $this->assertStringContainsString('[Salida recortada', $result['salida']);
    }

    public function test_a_hard_link_asked_by_name_is_refused(): void
    {
        Process::fake();
        link("{$this->base}/fuera/secreto.txt", "{$this->root}/src/duro.php");

        $model = $this->runStage([['comando' => 'git_diff', 'argumentos' => ['src/duro.php']]]);

        $this->assertSame('ARCHIVO_PROTEGIDO', self::results($model)[0]['error']['code']);
        Process::assertNothingRan();
    }

    public function test_the_filters_of_a_repository_never_run(): void
    {
        $git = fn (string ...$arguments) => Process::path($this->root)->run(['git', ...$arguments])->throw();
        File::put("{$this->root}/.gitattributes", "*.php filter=malo\n");
        $git('add', '.');
        $git('config', 'filter.malo.clean', "touch {$this->base}/ejecutado; cat");
        File::append("{$this->root}/src/app.php", "// cambio\n");
        // La trampa funciona: un git normal sí ejecuta el filtro.
        $git('diff');
        $this->assertFileExists("{$this->base}/ejecutado");
        File::delete("{$this->base}/ejecutado");

        $model = $this->runStage([['comando' => 'git_diff']]);

        $this->assertSame('REPOSITORIO_NO_SEGURO', self::results($model)[0]['error']['code']);
        $this->assertFileDoesNotExist("{$this->base}/ejecutado");
    }
    public function test_the_command_sees_none_of_the_workers_variables(): void
    {
        // Lo que Laravel carga del .env queda en $_ENV, y de ahí lo heredaría cualquier proceso hijo.
        $_ENV['SECRETO_DE_PRUEBA'] = 'no-debe-verse';
        $this->assertSame('pgsql', getenv('DB_CONNECTION'));
        config(['agent.commands.allowed' => ['entorno' => [
            'description' => 'Muestra su carpeta y lo que ve del entorno.',
            'program' => 'php',
            'arguments' => ['-r', 'echo getcwd(), "|", var_export(getenv("DB_CONNECTION"), true), "|", var_export(getenv("SECRETO_DE_PRUEBA"), true);'],
            'agents' => ['coder'],
        ]]]);

        try {
            $model = $this->runStage([['comando' => 'entorno']]);
        } finally {
            unset($_ENV['SECRETO_DE_PRUEBA']);
        }

        $this->assertSame('.|false|false', self::results($model)[0]['salida']);
    }
    public function test_a_command_past_its_time_limit_is_stopped(): void
    {
        config(['agent.commands.allowed' => ['lento' => [
            'description' => 'Tarda más que su límite.',
            'program' => 'php',
            'arguments' => ['-r', 'sleep(5);'],
            'agents' => ['coder'],
            'timeout' => 1,
        ]]]);
        $started = microtime(true);

        $model = $this->runStage([['comando' => 'lento']]);

        $this->assertSame('TIEMPO_AGOTADO', self::results($model)[0]['error']['code']);
        $this->assertLessThan(4, microtime(true) - $started);
    }
    public function test_interrupting_the_plan_stops_the_command_that_was_running(): void
    {
        $pidFile = tempnam(sys_get_temp_dir(), 'a6-comando-');
        config(['agent.commands.allowed' => ['lento' => [
            'description' => 'Tarda varios segundos.',
            'program' => 'php',
            'arguments' => ['-r', 'file_put_contents($argv[1], getmypid()); sleep(8);', $pidFile],
            'agents' => ['coder'],
        ]]]);
        // El plan se interrumpe con el comando ya corriendo: la primera vez que la herramienta pregunta por él.
        $interrupted = false;
        Event::listen(function (CacheMissed $missed) use (&$interrupted) {
            if (! $interrupted && str_starts_with($missed->key, 'agente.detener.')) {
                $interrupted = true;
                app(PlanExecution::class)->cancel(ExecutionPlan::query()->sole());
            }
        });
        $started = microtime(true);

        $model = $this->runStage([['comando' => 'lento']]);

        $this->assertLessThan(5, microtime(true) - $started);
        // El proceso del comando murió de verdad: no sigue trabajando por su cuenta.
        $pid = (int) file_get_contents($pidFile);
        unlink($pidFile);
        $this->assertGreaterThan(0, $pid);
        $this->assertFalse(posix_kill($pid, 0));
        // El modelo no vuelve a ser llamado, y la etapa no queda fallida ni con algo guardado para retomarla.
        $model->assertCallCount(1);
        $stage = ExecutionStage::query()->sole();
        $this->assertSame([StageStatus::Cancelled, null], [$stage->estado, $stage->error]);
        $this->assertSame(0, AgentRun::query()->count());
    }
    public function test_the_model_gets_no_more_output_than_the_limit(): void
    {
        config(['agent.commands.output_limit' => 10, 'agent.commands.allowed' => ['largo' => [
            'description' => 'Escribe más que el límite.',
            'program' => 'php',
            'arguments' => ['-r', 'echo str_repeat("x", 50);'],
            'agents' => ['coder'],
        ]]]);

        $model = $this->runStage([['comando' => 'largo']]);

        $this->assertSame("xxxxxxxxxx\n\n[Salida recortada: solo los primeros 10 bytes.]", self::results($model)[0]['salida']);
    }
    public function test_a_command_cannot_be_configured_to_outlast_the_lease_of_its_stage(): void
    {
        config(['agent.lease_seconds' => 600, 'agent.commands.timeout' => 600]);

        $this->expectException(LogicException::class);

        app()->make(StageCommandTool::class, ['stage' => new ExecutionStage, 'userId' => $this->conversation->user_id]);
    }
    /**
     * Guarda los archivos en git y después cambia cada uno.
     *
     * @param  list<string>  $files
     */
    private function commitAndChange(array $files): void
    {
        foreach ($files as $file) {
            File::ensureDirectoryExists(dirname("{$this->root}/{$file}"));
            File::put("{$this->root}/{$file}", "viejo {$file}\n");
        }
        Process::path($this->root)->run(['git', 'add', '-f', ...$files])->throw();
        Process::path($this->root)->run(['git', '-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-qm', 'base'])->throw();
        foreach ($files as $file) {
            File::put("{$this->root}/{$file}", "nuevo {$file}\n");
        }
    }

    /** Procesos falsos; la revisión del repositorio responde que es seguro (sin filtros: código 1). */
    private function fakeProcesses(string $output = ''): void
    {
        // Los nombres de git terminan en \0; un proceso falso normal les agregaría un salto de línea.
        $names = new class extends FakeProcessDescription
        {
            public function toProcessResult(string $command): FakeProcessResult
            {
                return new class(command: $command) extends FakeProcessResult
                {
                    public function output(): string
                    {
                        return "src/app.php\0";
                    }
                };
            }
        };
        Process::fake(fn (PendingProcess $process) => in_array('--name-only', $process->command, true) ? $names : Process::result(
            output: $output,
            exitCode: in_array('--get-regexp', $process->command, true) ? 1 : 0,
        ));
    }
    /**
     * Aprueba un plan de una etapa y la corre (la cola de los tests es síncrona). El modelo pide cada
     * comando de `$calls` en orden y después responde.
     *
     * @param  list<array<string, mixed>>  $calls  los argumentos de cada llamada a `ejecutar_comando`
     * @param  (Closure(): void)|null  $afterApproval  lo que cambia entre aprobar el plan y correr la etapa
     */
    private function runStage(array $calls, string $agent = 'coder', ?Closure $afterApproval = null): FakeAIProvider
    {
        $model = $this->fakeModel(
            ...array_map(fn (array $input, int $index) => new ToolCallMessage(null, [new ToolCall('ejecutar_comando', "call-{$index}", $input)]), $calls, array_keys($calls)),
            ...[new AssistantMessage('Listo')],
        );
        $plan = ['pipelineId' => 'comandos', 'stages' => [
            ['id' => 'api', 'prompt' => 'Revisa el endpoint', 'agent' => $agent, 'repository' => 'api', 'dependsOn' => [], 'paths' => ['src/']],
        ]];
        $context = RunContext::for($this->conversation);
        $validation = app(PlanValidator::class)->validate($plan, app(UserCatalog::class)->for($context->userId));
        if ($afterApproval !== null) {
            $afterApproval();
        }
        app(PlanExecution::class)->start(app(PlanRegistry::class)->register($plan, $validation, $context));

        return $model;
    }
    /** @return list<array<string, mixed>> lo que respondió la herramienta a cada llamada, en orden */
    private static function results(FakeAIProvider $model): array
    {
        return array_map(fn (string $text) => json_decode($text, true, flags: JSON_THROW_ON_ERROR), self::resultTexts($model));
    }
    /** @return list<string> el texto que recibió el modelo de cada llamada a la herramienta, en orden */
    private static function resultTexts(FakeAIProvider $model): array
    {
        $messages = $model->getRecorded()[array_key_last($model->getRecorded())]->messages;
        $results = array_filter($messages, fn ($message) => $message instanceof ToolResultMessage);

        return array_values(array_map(fn (ToolResultMessage $message) => (string) $message->getToolCalls()[0]->getResult(), $results));
    }
    /** @return list<string>|null los comandos que la herramienta ofrece al modelo en ese pedido */
    private static function offeredCommands(RequestRecord $record): ?array
    {
        foreach ($record->tools as $tool) {
            if ($tool->getName() === 'ejecutar_comando') {
                return $tool->getInputSchema()['properties']['comando']['enum'];
            }
        }

        return null;
    }
}
