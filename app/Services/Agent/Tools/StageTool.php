<?php

namespace App\Services\Agent\Tools;

use App\Models\ExecutionStage;
use App\Models\Repository;
use App\Models\User;
use App\Services\Agent\StageNotCompleted;
use App\Services\Agent\StagePermissionRevoked;
use App\Services\Plans\PlanCatalog;
use App\Services\Plans\ProtectedFiles;
use App\Services\Plans\RepositoryPaths;
use Illuminate\Support\Facades\Log;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolOutput;

/**
 * Lo común de las herramientas de una etapa: para quién trabajan, la autorización de Laravel en cada
 * llamada, la carpeta real del repositorio, cómo se rechaza y el registro de cada intento.
 */
abstract class StageTool extends Tool
{
    protected const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    protected const PROTECTED = 'Ese archivo puede tener contraseñas o claves, o es un enlace duro a otro archivo: no se lee.';

    protected ExecutionStage $stage;

    protected int $userId;

    public function __construct(private readonly PlanCatalog $catalog) {}

    /** La herramienta de una etapa: la etapa y quien pidió el plan los fija PHP, nunca el modelo. */
    public function for(ExecutionStage $stage, int $userId): static
    {
        $tool = clone $this;
        $tool->stage = $stage;
        $tool->userId = $userId;

        return $tool;
    }

    /**
     * Se lee en cada llamada, sin caché: un permiso quitado a mitad de la etapa ya cuenta en la siguiente.
     *
     * @throws StagePermissionRevoked
     */
    protected function authorize(string $request): void
    {
        $active = (bool) User::query()->find($this->userId)?->isActive();
        $catalog = $this->catalog->for($this->userId);
        if (! $active || ! $catalog->hasAgentIn($this->stage->repositorio, $this->stage->agente)
            || ! $catalog->allows($this->stage->repositorio, $this->stage->acceso)) {
            $this->log($request, 'PERMISO_REVOCADO');

            throw new StagePermissionRevoked;
        }
    }

    /**
     * La carpeta real del repositorio de la etapa.
     *
     * @throws StageNotCompleted si no está en este servidor: el modelo no lo puede resolver
     */
    protected function root(): string
    {
        $root = RepositoryPaths::root((string) Repository::query()->where('slug', $this->stage->repositorio)->value('ruta_raiz'));
        if ($root === null) {
            $this->log($this->name, 'REPOSITORIO_NO_DISPONIBLE');

            throw StageNotCompleted::repositoryMissing();
        }

        return $root;
    }

    /** @param  array<string, mixed>|null  $details */
    protected function refuse(string $request, string $code, string $message, ?array $details = null): ToolOutput
    {
        $this->log($request, $code);

        return ToolOutput::error(json_encode([
            'ejecutado' => false,
            'error' => ['code' => $code, 'message' => $message, 'details' => $details],
        ], self::JSON_FLAGS | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Cada intento queda registrado, con quién y qué pidió; nunca el resultado, que puede traer datos del
     * repositorio.
     *
     * @param  array<string, int>  $extra
     */
    protected function log(string $request, string $outcome, array $extra = []): void
    {
        Log::info($this->name === 'ejecutar_comando' ? 'Comando de etapa' : 'Lectura de etapa', [
            'etapa' => $this->stage->getKey(),
            'tenant' => tenant('id'),
            'usuario' => $this->userId,
            'agente' => $this->stage->agente,
            'comando' => $request,
            'argumentos' => $this->getInputs()['argumentos'] ?? $this->getInputs(),
            'resultado' => $outcome,
            ...$extra,
        ]);
    }

    /**
     * La ruta real (relativa a la raíz) que pide el modelo, o el rechazo. Con los enlaces resueltos tiene
     * que quedar dentro de las rutas de la etapa y no estar protegida, ni por su nombre ni por su destino.
     */
    protected function readable(string $root, string $path): string|ToolOutput
    {
        $resolved = RepositoryPaths::inside($root, $path, $this->stage->rutas);
        if ($resolved === null && RepositoryPaths::isMissing($root, $path, $this->stage->rutas)) {
            return $this->refuse($this->name, 'RUTA_NO_EXISTE', 'Esa ruta no existe.', ['ruta' => $path]);
        }
        if ($resolved === null) {
            return $this->refuse($this->name, 'RUTA_NO_AUTORIZADA', 'La ruta tiene que existir y estar dentro de las rutas de la etapa.', ['ruta' => $path, 'rutas' => $this->stage->rutas]);
        }
        if (ProtectedFiles::covers($path) || ProtectedFiles::hides($root, $resolved)) {
            return $this->refuse($this->name, 'ARCHIVO_PROTEGIDO', self::PROTECTED, ['ruta' => $path]);
        }

        return $resolved;
    }
}
