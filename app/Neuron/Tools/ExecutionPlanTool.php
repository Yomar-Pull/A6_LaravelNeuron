<?php

namespace App\Neuron\Tools;

use App\Enums\PlanStatus;
use App\Models\User;
use App\Neuron\RunContext;
use App\Permissions\Catalog;
use App\Permissions\UserCatalog;
use App\Plans\Exceptions\PlanRejected;
use App\Plans\PlanExecution;
use App\Plans\PlanRegistry;
use App\Plans\PlanValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolOutput;
use stdClass;

/**
 * `registrar_plan`: el agente propone un plan (etapas, agentes, repositorios, rutas y dependencias).
 *
 * 1. Laravel lo valida contra los permisos vigentes. Si no pasa, el modelo recibe el código y los
 *    motivos al instante, sin molestar al usuario.
 * 2. Si pasa, NeuronAI pausa la ejecución y la guarda: el usuario lo aprueba o lo rechaza en otra
 *    petición, cuando quiera.
 * 3. Aprobado, se valida otra vez (un permiso pudo cambiar mientras esperaba), se registra y sus
 *    etapas empiezan a correr en workers. Rechazado, el modelo recibe el motivo del usuario.
 *
 * El esquema se escribe a mano en herramienta-plan.json (no con las propiedades de NeuronAI): es el
 * mismo que usa el validador, y aquí solo se le agregan como opciones los agentes y repos del usuario.
 */
final class ExecutionPlanTool extends Tool
{
    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    private readonly stdClass $definition;
    /** El usuario lo fija PHP al crear la herramienta, nunca el modelo. */
    public function __construct(
        private readonly RunContext $context,
        private readonly UserCatalog $catalog,
        private readonly PlanValidator $validator,
        private readonly PlanRegistry $registry,
        private readonly PlanExecution $execution,
    ) {
        // Sin `assoc`: los objetos del esquema siguen siendo objetos, así un `{}` no se envía como `[]`.
        $this->definition = json_decode((string) file_get_contents(config('agent.plan_tool')), false, 512, JSON_THROW_ON_ERROR);
        $this->name = $this->definition->name;
        $this->description = $this->definition->description;
    }
    /** @return array<string, mixed> el esquema con los agentes y repositorios del usuario como únicas opciones */
    public function getInputSchema(): array
    {
        $catalog = $this->currentCatalog();
        // Copia profunda que conserva los objetos JSON.
        $parameters = json_decode(json_encode($this->definition->parameters, self::JSON_FLAGS), false);
        $stage = $parameters->properties->stages->items->properties;
        $stage->agent = self::restrict($stage->agent, $catalog->agentSlugs(), self::agentGuide($catalog));
        $stage->repository = self::restrict($stage->repository, $catalog->plannableSlugs(), $catalog->repositoryGuide());

        return (array) $parameters;
    }
    /** Solo un plan válido llega al usuario; uno inválido vuelve directo al modelo desde __invoke(). */
    protected function approvalPolicy(): bool|string
    {
        if (! $this->userIsActive()) {
            return false;
        }
        try {
            $this->validator->validate($this->getInputs(), $this->currentCatalog());
            $this->registry->ensureRegistrable($this->getInputs(), $this->context);
        } catch (PlanRejected) {
            return false;
        }

        return 'El plan es válido para tus permisos. Apruébalo para registrarlo o recházalo con un motivo.';
    }
    public function __invoke(): ToolOutput|string
    {
        if (! $this->userIsActive()) {
            return self::failure('USUARIO_INACTIVO', 'El usuario ya no está activo en esta empresa.');
        }
        $plan = $this->getInputs();
        try {
            // El catálogo se vuelve a leer: un permiso quitado mientras se esperaba la aprobación ya no cuenta.
            $validation = $this->validator->validate($plan, $this->currentCatalog(), approving: true);
            // Todo o nada: si el proceso muere a mitad, NeuronAI no repite la herramienta, y un plan
            // registrado sin etapas no correría nunca.
            $record = DB::transaction(function () use ($plan, $validation) {
                $record = $this->registry->register($plan, $validation, $this->context);
                $this->execution->start($record);

                return $record;
            });
        } catch (PlanRejected $rejection) {
            Log::info('Plan rechazado', [
                'tenant' => tenant('id'),
                'usuario' => $this->context->userId,
                'conversacion' => $this->context->conversationId,
                'pipeline' => $plan['pipelineId'] ?? null,
                'momento' => 'registrar',
                'codigo' => $rejection->errorCode,
                'detalles' => $rejection->details,
            ]);

            return self::failure($rejection->errorCode, $rejection->getMessage(), $rejection->details);
        }

        return json_encode([
            'pipelineId' => $record->pipeline_id,
            'registrado' => true,
            'autorizado' => true,
            'ejecutado' => false,
            // Repetir un plan que ya terminó devuelve su registro, pero no lo ejecuta otra vez.
            'enEjecucion' => $record->refresh()->estado === PlanStatus::Running,
            'validacion' => $record->validacion,
        ], self::JSON_FLAGS);
    }
    private function currentCatalog(): Catalog
    {
        return $this->catalog->for($this->context->userId);
    }
    private function userIsActive(): bool
    {
        return User::query()->find($this->context->userId)?->isActive() ?? false;
    }
    /** @param  array<string, mixed>|null  $details */
    private static function failure(string $code, string $message, ?array $details = null): ToolOutput
    {
        return ToolOutput::error(json_encode([
            'registrado' => false,
            'autorizado' => false,
            'ejecutado' => false,
            'error' => ['code' => $code, 'message' => $message, 'details' => $details],
        ], self::JSON_FLAGS));
    }
    /**
     * Sin opciones, el campo no admite ningún valor (`false` en JSON Schema): el modelo no puede
     * proponer etapas y debe pedir que le asignen permisos.
     *
     * @param  list<string>  $allowed
     */
    private static function restrict(stdClass $property, array $allowed, ?string $guide = null): stdClass|false
    {
        if ($allowed === []) {
            return false;
        }
        $property->enum = $allowed;
        if ($guide !== null) {
            $property->description = trim(($property->description ?? '')."\n".$guide);
        }

        return $property;
    }
    /** Qué hace cada agente, para que el modelo elija por su función y no por el nombre. */
    private static function agentGuide(Catalog $catalog): string
    {
        return implode("\n", array_map(
            fn (string $slug, ?string $description) => "- {$slug}: ".($description ?? 'sin descripción'),
            array_keys($catalog->agents),
            $catalog->agents,
        ));
    }
}
