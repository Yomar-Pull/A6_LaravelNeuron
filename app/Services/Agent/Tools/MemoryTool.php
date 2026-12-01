<?php

namespace App\Services\Agent\Tools;

use App\Models\Memory;
use App\Services\Agent\RunContext;
use App\Services\Plans\PlanCatalog;
use Illuminate\Database\Eloquent\Builder;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Tools\ToolProperty;

/**
 * Lo común de las herramientas de memoria (guardar_memoria, buscar_memoria, leer_memoria): trabajan
 * siempre sobre las memorias del usuario de la conversación, que fija PHP con `for()` y nunca el
 * modelo, y solo admiten repositorios de su catálogo vigente.
 */
abstract class MemoryTool extends Tool
{
    protected const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    protected RunContext $context;

    public function __construct(private readonly PlanCatalog $catalog) {}

    /** La herramienta de una conversación concreta: sus propiedades se arman con el catálogo de ese usuario. */
    public function for(RunContext $context): static
    {
        $tool = clone $this;
        $tool->context = $context;
        $tool->properties = [];

        return $tool;
    }

    /** Las memorias del usuario de la conversación, en su tenant (BelongsToTenant). @return Builder<Memory> */
    protected function memories(): Builder
    {
        return Memory::query()->ofUser($this->context->userId);
    }

    /** Opcional: uno de los repositorios del usuario, o ninguno para una memoria general. */
    protected function repositoryProperty(string $description): ToolProperty
    {
        return new ToolProperty(
            name: 'repositorio',
            type: PropertyType::STRING,
            description: $description,
            enum: $this->repositories(),
        );
    }

    protected function allowsRepository(?string $repository): bool
    {
        return $repository === null || in_array($repository, $this->repositories(), true);
    }

    /** @return array<string, mixed> */
    protected static function present(Memory $memory): array
    {
        return [
            'id' => $memory->id,
            'repositorio' => $memory->repositorio,
            'contenido' => $memory->contenido,
            'actualizadaEn' => $memory->updated_at?->toIso8601String(),
        ];
    }

    /** Un error que vuelve al modelo con su código, para que corrija la llamada o avise al usuario. */
    protected static function failure(string $code, string $message): ToolOutput
    {
        return ToolOutput::error(json_encode(['error' => ['code' => $code, 'message' => $message]], self::JSON_FLAGS));
    }

    /** @return list<string> */
    private function repositories(): array
    {
        return $this->catalog->for($this->context->tenantId, $this->context->userId)->repositorySlugs();
    }
}
