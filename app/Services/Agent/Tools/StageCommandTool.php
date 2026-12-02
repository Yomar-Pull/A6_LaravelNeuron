<?php

namespace App\Services\Agent\Tools;

use App\Enums\TenantStatus;
use App\Enums\UserStatus;
use App\Models\ExecutionStage;
use App\Models\Repository;
use App\Models\User;
use App\Services\Agent\StagePermissionRevoked;
use App\Services\Plans\PlanCatalog;
use App\Services\Plans\RepositoryPaths;
use FilesystemIterator;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use LogicException;
use NeuronAI\Tools\ArrayProperty;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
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
 *    se detiene (StagePermissionRevoked): el modelo no puede corregir un permiso.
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
 * repositorio en el servidor.
 */
final class StageCommandTool extends Tool
{
    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    private ExecutionStage $stage;
    private int $userId;
    /**
     * @param  array<string, array{description: string, program: string, arguments: list<string>, options?: list<string>, paths?: bool, separator?: string, agents: list<string>, timeout?: int}>  $commands
     * @param  int  $timeout  los segundos que puede durar un comando que no fija los suyos
     * @param  int  $outputLimit  los bytes de salida que recibe el modelo; el resto se descarta
     */
    public function __construct(
        private readonly PlanCatalog $catalog,
        private readonly array $commands,
        private readonly int $timeout,
        private readonly int $outputLimit,
    ) {
        $this->name = 'ejecutar_comando';
        $this->description = 'Ejecuta en la raíz del repositorio de la etapa uno de los comandos permitidos para tu agente. Los comandos solo miran el código.';
    }
    /** La herramienta de una etapa: la etapa y quien pidió el plan los fija PHP, nunca el modelo. */
    public function for(ExecutionStage $stage, int $userId): self
    {
        $tool = clone $this;
        $tool->stage = $stage;
        $tool->userId = $userId;

        return $tool;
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
     * @throws StagePermissionRevoked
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
        $root = RepositoryPaths::root((string) Repository::query()->where('slug', $this->stage->repositorio)->value('ruta_raiz'));
        if ($root === null) {
            return $this->refuse($comando, 'REPOSITORIO_NO_DISPONIBLE', 'La carpeta del repositorio no está en este servidor; no se puede ejecutar ningún comando.');
        }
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

        return $this->run($comando, $command, $root, [...$options, ...$separator, ...$paths]);
    }
    /** Se lee en cada llamada, sin caché: un permiso quitado a mitad de la etapa ya cuenta en el comando siguiente. */
    private function authorize(string $name): void
    {
        $active = User::query()
            ->whereKey($this->userId)
            ->where('tenant_id', $this->stage->tenant_id)
            ->where('estado', UserStatus::Active)
            ->whereHas('tenant', fn ($tenant) => $tenant->where('estado', TenantStatus::Active))
            ->exists();
        $catalog = $this->catalog->for($this->stage->tenant_id, $this->userId);
        if (! $active || ! $catalog->hasAgent($this->stage->agente) || ! $catalog->hasRepository($this->stage->repositorio)
            || ! array_all($this->stage->rutas, fn (string $path) => $catalog->allows($this->stage->repositorio, $path, $this->stage->acceso))) {
            $this->log($name, 'PERMISO_REVOCADO');

            throw new StagePermissionRevoked;
        }
    }
    /**
     * @param  array{program: string, arguments: list<string>, timeout?: int}  $command
     * @param  list<string>  $extra  los argumentos ya validados
     */
    private function run(string $name, array $command, string $root, array $extra): ToolOutput|string
    {
        $timeout = $command['timeout'] ?? $this->timeout;
        $started = hrtime(true);
        try {
            $result = Process::path($root)
                ->timeout($timeout)
                ->env(self::environment($root))
                ->run([self::program($command['program']), ...$command['arguments'], ...$extra]);
        } catch (ProcessTimedOutException) {
            $this->log($name, 'TIEMPO_AGOTADO');

            return ToolOutput::error(json_encode([
                'ejecutado' => true,
                'error' => ['code' => 'TIEMPO_AGOTADO', 'message' => "El comando superó el límite de {$timeout} segundos y se detuvo."],
            ], self::JSON_FLAGS));
        }
        $this->log($name, 'EJECUTADO', ['codigo_salida' => $result->exitCode(), 'duracion_ms' => intdiv(hrtime(true) - $started, 1_000_000)]);

        return json_encode([
            'comando' => $name,
            'argumentos' => $this->getInputs()['argumentos'] ?? [],
            'codigo_salida' => $result->exitCode(),
            'salida' => $this->clip($result->output(), $root),
            'errores' => $this->clip($result->errorOutput(), $root),
        ], self::JSON_FLAGS);
    }
    /** @return array<string, array{description: string, program: string, arguments: list<string>, options?: list<string>, paths?: bool, separator?: string, agents: list<string>, timeout?: int}> */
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
    /** @param  array<string, mixed>|null  $details */
    private function refuse(string $name, string $code, string $message, ?array $details = null): ToolOutput
    {
        $this->log($name, $code);

        return ToolOutput::error(json_encode([
            'ejecutado' => false,
            'error' => ['code' => $code, 'message' => $message, 'details' => $details],
        ], self::JSON_FLAGS));
    }
    /**
     * Cada intento queda registrado, ejecutado o no, con quién y qué pidió; nunca la salida, que puede
     * traer datos del repositorio.
     *
     * @param  array<string, int>  $extra
     */
    private function log(string $name, string $outcome, array $extra = []): void
    {
        Log::info('Comando de etapa', [
            'etapa' => $this->stage->getKey(),
            'tenant' => $this->stage->tenant_id,
            'usuario' => $this->userId,
            'agente' => $this->stage->agente,
            'comando' => $name,
            'argumentos' => $this->getInputs()['argumentos'] ?? [],
            'resultado' => $outcome,
            ...$extra,
        ]);
    }
}
