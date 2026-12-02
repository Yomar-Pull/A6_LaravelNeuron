<?php

namespace App\Services\Agent\Tools;

use App\Enums\TenantStatus;
use App\Enums\UserStatus;
use App\Models\ExecutionStage;
use App\Models\Repository;
use App\Models\User;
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
        $active = User::query()
            ->whereKey($this->userId)
            ->where('tenant_id', $this->stage->tenant_id)
            ->where('estado', UserStatus::Active)
            ->whereHas('tenant', fn ($tenant) => $tenant->where('estado', TenantStatus::Active))
            ->exists();
        $catalog = $this->catalog->for($this->stage->tenant_id, $this->userId);
        if (! $active || ! $catalog->hasAgent($this->stage->agente) || ! $catalog->hasRepository($this->stage->repositorio)
            || ! array_all($this->stage->rutas, fn (string $path) => $catalog->allows($this->stage->repositorio, $path, $this->stage->acceso))) {
            $this->log($request, 'PERMISO_REVOCADO');

            throw new StagePermissionRevoked;
        }
    }

    /** La carpeta real del repositorio de la etapa, o null si no está en este servidor. */
    protected function root(): ?string
    {
        return RepositoryPaths::root((string) Repository::query()->where('slug', $this->stage->repositorio)->value('ruta_raiz'));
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
            'tenant' => $this->stage->tenant_id,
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
        if (ProtectedFiles::covers($path) || ProtectedFiles::covers($resolved)) {
            return $this->refuse($this->name, 'ARCHIVO_PROTEGIDO', 'Ese archivo puede tener contraseñas o claves y no se lee.', ['ruta' => $path]);
        }

        return $resolved;
    }
}
