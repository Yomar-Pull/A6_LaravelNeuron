<?php

namespace App\Neuron\Tools;

use App\Models\ExecutionStage;
use App\Neuron\Exceptions\StageError;
use App\Plans\Paths\ProtectedFiles;
use App\Plans\Paths\RepositoryPaths;
use App\Plans\PlanCatalog;
use App\Plans\PlanInterruptions;
use FilesystemIterator;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use LogicException;
use NeuronAI\Tools\ArrayProperty;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Tools\ToolProperty;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Process\ExecutableFinder;
use UnexpectedValueException;

/**
 * `ejecutar_comando`: una etapa ejecuta uno de los comandos de su agente (config `agent.commands`).
 *
 * En cada llamada, antes de ejecutar nada:
 * 1. Quien pidió el plan sigue activo y conserva el agente y el permiso en las rutas de la etapa. Si no, la etapa
 *    se detiene (StageError): el modelo no puede corregir un permiso.
 * 2. El comando está en la lista del agente. El modelo elige un nombre; el programa y sus argumentos
 *    fijos salen de la configuración, nunca del modelo.
 * 3. Cada argumento extra es una opción permitida o una ruta que, con sus enlaces resueltos, existe y
 *    queda dentro de las rutas de la etapa.
 * Lo rechazado vuelve al modelo con un código, para que pida otra cosa.
 *
 * Sin rutas, el comando se limita a las de la etapa. Git solo corre si el repositorio es seguro.
 *
 * El comando corre sin shell (`;` o `&&` son texto), en la raíz real del repositorio, con límite de
 * tiempo y de salida y sin las variables del worker: Laravel copia el .env al entorno del proceso, y el
 * comando no debe ver APP_KEY, la base de datos ni ninguna clave. La salida no muestra dónde está el
 * repositorio en el servidor. Si interrumpen el plan mientras corre, el comando se detiene.
 */
final class StageCommandTool extends StageTool
{
    protected string $name = 'ejecutar_comando';

    protected ?string $description = 'Ejecuta en la raíz del repositorio de la etapa uno de los comandos permitidos para tu agente. Los comandos solo miran el código.';

    /** @var array<string, array{description: string, program: string, arguments: list<string>, options?: list<string>, paths?: bool, separator?: string, names?: list<string>, agents: list<string>, timeout?: int}> */
    private readonly array $commands;

    /** Los segundos que puede durar un comando que no fija los suyos. */
    private readonly int $timeout;

    /** Los bytes de salida que recibe el modelo; el resto se descarta. */
    private readonly int $outputLimit;

    public function __construct(ExecutionStage $stage, int $userId, PlanCatalog $catalog)
    {
        parent::__construct($stage, $userId, $catalog);
        ['allowed' => $this->commands, 'timeout' => $this->timeout, 'output_limit' => $this->outputLimit] = config('agent.commands');
        if (max([$this->timeout, ...array_column($this->commands, 'timeout')]) >= config('agent.lease_seconds')) {
            throw new LogicException('Un comando de etapa no puede durar tanto como la reserva de su etapa: baja agent.commands.timeout o sube agent.lease_seconds.');
        }
    }

    /** @return array<string, string> nombre => descripción de los comandos que tiene el agente de la etapa */
    public function menu(): array
    {
        return array_map(fn (array $command) => $command['description'], $this->agentCommands());
    }
    protected function properties(): array
    {
        $menu = $this->menu();

        return [
            ToolProperty::make(
                name: 'comando',
                type: PropertyType::STRING,
                description: "El comando a ejecutar:\n".implode("\n", array_map(fn (string $name, string $description) => "- {$name}: {$description}", array_keys($menu), $menu)),
                required: true,
                enum: array_keys($menu),
            ),
            ArrayProperty::make(
                name: 'argumentos',
                description: 'Opcional. Opciones permitidas del comando y rutas relativas a la raíz del repositorio, dentro de las rutas de la etapa.',
                items: ToolProperty::make(name: 'argumento', type: PropertyType::STRING),
            ),
        ];
    }
    /**
     * @param  list<mixed>  $argumentos
     *
     * @throws StageError
     */
    public function __invoke(string $comando, array $argumentos = []): ToolOutput|string
    {
        $this->authorize($comando);
        $command = $this->agentCommands()[$comando] ?? null;
        // NeuronAI ya rechaza un nombre fuera de la lista (el `enum` del esquema); esto es la segunda
        // barrera, por si un proveedor o una versión nueva no lo hiciera.
        if ($command === null) {
            return $this->refuse($comando, 'COMANDO_NO_AUTORIZADO', 'Ese comando no está en la lista de tu agente.', ['permitidos' => array_keys($this->menu())]);
        }
        $root = $this->root();
        $options = [];
        $paths = [];
        foreach ($argumentos as $argument) {
            if (is_string($argument) && self::matchesAny($argument, $command['options'] ?? [])) {
                $options[] = $argument;

                continue;
            }
            // Lo que no es una opción permitida solo puede ser una ruta; algo que empieza con `-` nunca lo es.
            if (! is_string($argument) || str_starts_with($argument, '-') || ! ($command['paths'] ?? false)) {
                return $this->refuse($comando, 'ARGUMENTO_NO_AUTORIZADO', 'Ese argumento no está permitido para este comando.', ['argumento' => $argument]);
            }
            $path = RepositoryPaths::inside($root, $argument, $this->stage->rutas);
            if ($path === null && RepositoryPaths::isMissing($root, $argument, $this->stage->rutas)) {
                return $this->refuse($comando, 'RUTA_NO_EXISTE', 'Esa ruta no existe.', ['ruta' => $argument]);
            }
            if ($path === null) {
                return $this->refuse($comando, 'RUTA_NO_AUTORIZADA', 'La ruta tiene que existir y estar dentro de las rutas de la etapa.', ['ruta' => $argument, 'rutas' => $this->stage->rutas]);
            }
            if (ProtectedFiles::covers($argument) || ProtectedFiles::hides($root, $path)) {
                return $this->refuse($comando, 'ARCHIVO_PROTEGIDO', self::PROTECTED, ['ruta' => $argument]);
            }
            $paths[] = $path;
        }
        // Sin rutas, git mostraría todo el repositorio: se limita a las de la etapa.
        if ($paths === [] && ($command['paths'] ?? false)) {
            $paths = array_values(array_filter(array_map(
                fn (string $path) => RepositoryPaths::inside($root, $path, $this->stage->rutas),
                $this->stage->rutas,
            ), fn (?string $path) => $path !== null));
            if ($paths === []) {
                return $this->refuse($comando, 'RUTA_NO_AUTORIZADA', 'Ninguna de las rutas de la etapa existe en el repositorio.', ['rutas' => $this->stage->rutas]);
            }
        }
        if ($command['program'] === 'git' && ! self::isSafeGitRepository($root)) {
            return $this->refuse($comando, 'REPOSITORIO_NO_SEGURO', 'El repositorio no tiene su propia carpeta .git, esta lee datos de otra, o su configuración define filtros que ejecutan programas.');
        }
        $separator = $paths !== [] && isset($command['separator']) ? [$command['separator']] : [];
        $extra = [...$options, ...$separator, ...$paths];

        try {
            return isset($command['names'])
                ? $this->runOnVisibleFiles($comando, $command, $root, $options, $extra)
                : $this->answer($comando, $this->runProcess($comando, $command, $root, $extra), $root);
        } catch (ProcessTimedOutException) {
            return $this->timedOut($comando, $command);
        }
    }

    /**
     * Un comando que muestra contenido: primero se le piden los nombres y después corre solo sobre los
     * archivos que la etapa puede ver. Una carpeta de la etapa puede tener un `.env` guardado en git.
     *
     * @param  array{program: string, arguments: list<string>, separator?: string, names: list<string>, timeout?: int}  $command
     * @param  list<string>  $options
     * @param  list<string>  $extra  los argumentos ya validados, con las rutas
     */
    private function runOnVisibleFiles(string $name, array $command, string $root, array $options, array $extra): string
    {
        $listing = $this->runProcess($name, $command, $root, [...$command['names'], ...$extra]);
        if ($listing->failed()) {
            return $this->answer($name, $listing, $root);
        }
        // Git repite el nombre de un archivo con conflictos.
        $changed = array_values(array_unique(array_filter(explode("\0", $listing->output()), fn (string $file) => $file !== '')));
        $visible = array_values(array_filter($changed, fn (string $file) => ! ProtectedFiles::hides($root, $file)));
        $omitted = count($changed) - count($visible);
        // Sin archivos visibles no se corre: sin rutas, mostraría todo el repositorio.
        if ($visible === []) {
            return $this->answer($name, null, $root, $omitted);
        }
        // La salida repite cada nombre: los que pasan del límite se recortarían igual, y así la línea de
        // comandos nunca es demasiado larga.
        $bytes = 0;
        $shown = [];
        foreach ($visible as $file) {
            if ($shown !== [] && $bytes > $this->outputLimit) {
                break;
            }
            $shown[] = $file;
            $bytes += strlen($file);
        }
        $separator = isset($command['separator']) ? [$command['separator']] : [];

        return $this->answer($name, $this->runProcess($name, $command, $root, [...$options, ...$separator, ...$shown]), $root, $omitted);
    }
    /**
     * @param  array{program: string, arguments: list<string>, timeout?: int}  $command
     * @param  list<string>  $extra  los argumentos ya validados
     *
     * @throws ProcessTimedOutException
     * @throws StageError si interrumpieron el plan mientras corría
     */
    private function runProcess(string $name, array $command, string $root, array $extra): ProcessResult
    {
        $started = hrtime(true);
        $process = Process::path($root)
            ->timeout($command['timeout'] ?? $this->timeout)
            ->env(self::environment($root))
            ->start([self::program($command['program']), ...$command['arguments'], ...$extra]);
        // Mientras corre, cada medio segundo se pregunta si interrumpieron el plan: el comando se detiene.
        $checked = microtime(true);
        while ($process->running()) {
            $process->ensureNotTimedOut();
            if (microtime(true) - $checked >= 0.5) {
                $checked = microtime(true);
                if (PlanInterruptions::announced($this->stage->plan_id)) {
                    $process->stop(2);
                    $this->log($name, 'INTERRUMPIDO');

                    throw StageError::interrupted();
                }
            }
            usleep(10_000);
        }
        $result = $process->wait();
        $this->log($name, 'EJECUTADO', ['codigo_salida' => $result->exitCode(), 'duracion_ms' => intdiv(hrtime(true) - $started, 1_000_000)]);

        return $result;
    }

    /** @param  array{timeout?: int}  $command */
    private function timedOut(string $name, array $command): ToolOutput
    {
        $timeout = $command['timeout'] ?? $this->timeout;
        $this->log($name, 'TIEMPO_AGOTADO');

        return ToolOutput::error(json_encode([
            'ejecutado' => true,
            'error' => ['code' => 'TIEMPO_AGOTADO', 'message' => "El comando superó el límite de {$timeout} segundos y se detuvo."],
        ], self::JSON_FLAGS));
    }

    /** @param  int  $omitted  los archivos protegidos que no se muestran */
    private function answer(string $name, ?ProcessResult $result, string $root, int $omitted = 0): string
    {
        return json_encode([
            'comando' => $name,
            'argumentos' => $this->getInputs()['argumentos'] ?? [],
            'codigo_salida' => $result?->exitCode() ?? 0,
            'salida' => $this->clip($result?->output() ?? '', $root),
            'errores' => $this->clip($result?->errorOutput() ?? '', $root),
            ...($omitted > 0 ? ['archivos_protegidos_omitidos' => $omitted] : []),
        ], self::JSON_FLAGS);
    }

    /** @return array<string, array{description: string, program: string, arguments: list<string>, options?: list<string>, paths?: bool, separator?: string, names?: list<string>, agents: list<string>, timeout?: int}> */
    private function agentCommands(): array
    {
        return array_filter($this->commands, fn (array $command) => in_array($this->stage->agente, $command['agents'], true));
    }
    /**
     * El programa con su ruta completa, buscado en el PATH del worker y nunca en el repositorio, que
     * podría traer su propio `git`. `php` es el mismo PHP del worker.
     */
    private static function program(string $program): string
    {
        if ($program === 'php') {
            return PHP_BINARY;
        }

        return (new ExecutableFinder)->find($program) ?? throw new LogicException("El programa {$program} no está instalado en este servidor.");
    }
    /**
     * Ninguna variable del worker (cada una en false la quita) y solo lo necesario para correr: PATH, un
     * HOME temporal (sin la configuración global de git del servidor) e idioma.
     *
     * @return array<string, string|false>
     */
    private static function environment(string $root): array
    {
        return [
            ...array_fill_keys(array_keys(getenv() + $_ENV), false),
            'PATH' => (string) getenv('PATH'),
            'HOME' => sys_get_temp_dir(),
            'LANG' => 'C.UTF-8',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_TERMINAL_PROMPT' => '0',
            // Git no busca un repositorio por encima de la raíz ni trabaja en otra carpeta.
            'GIT_CEILING_DIRECTORIES' => dirname($root),
            'GIT_WORK_TREE' => $root,
            // Las rutas son literales, y mirar no escribe el índice ni descarga objetos.
            'GIT_LITERAL_PATHSPECS' => '1',
            'GIT_OPTIONAL_LOCKS' => '0',
            'GIT_NO_LAZY_FETCH' => '1',
        ];
    }
    /**
     * Con su propia carpeta .git (no un enlace ni un archivo que lleve a otra) y sin filtros, que git
     * ejecutaría al comparar archivos. Si no se puede comprobar, no es seguro: `git config` responde 1
     * solo cuando leyó la configuración y no encontró ninguno.
     */
    private static function isSafeGitRepository(string $root): bool
    {
        if (! is_dir("{$root}/.git") || is_link("{$root}/.git") || self::readsOutside("{$root}/.git")) {
            return false;
        }

        // Fuera de un repositorio `git config` también responde 1: antes se comprueba que git lo reconoce.
        $git = fn (string ...$arguments) => Process::path($root)->timeout(10)->env(self::environment($root))
            ->run([self::program('git'), ...$arguments])->exitCode();

        return $git('rev-parse', '--git-dir') === 0
            && $git('config', '--includes', '--get-regexp', '^filter\\..*\\.(clean|smudge|process)$') === 1;
    }
    /** Si la carpeta .git toma sus datos de otra: `commondir`, `alternates` o un enlace dentro de ella. */
    private static function readsOutside(string $git): bool
    {
        if (file_exists("{$git}/commondir") || file_exists("{$git}/objects/info/alternates")) {
            return true;
        }
        try {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($git, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
            foreach ($files as $file) {
                if ($file->isLink()) {
                    return true;
                }
            }
        } catch (UnexpectedValueException) {
            // Una carpeta que no se puede leer no se puede comprobar.
            return true;
        }

        return false;
    }
    /** @param  list<string>  $patterns */
    private static function matchesAny(string $argument, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $argument) === 1) {
                return true;
            }
        }

        return false;
    }
    /** Lo que recibe el modelo: hasta el límite, sin UTF-8 inválido y sin la ruta del repositorio en el servidor. */
    private function clip(string $output, string $root): string
    {
        $output = str_replace($root, '.', $output);
        $clipped = mb_scrub(substr($output, 0, $this->outputLimit), 'UTF-8');

        return strlen($output) > $this->outputLimit
            ? "{$clipped}\n\n[Salida recortada: solo los primeros {$this->outputLimit} bytes.]"
            : $clipped;
    }
}
