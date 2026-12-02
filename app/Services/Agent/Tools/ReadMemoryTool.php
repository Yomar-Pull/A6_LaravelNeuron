<?php

namespace App\Services\Agent\Tools;

use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Tools\ToolProperty;

/**
 * `leer_memoria`: devuelve una memoria completa del usuario por su id (el que da buscar_memoria).
 * La de otro usuario o tenant no existe para él.
 */
final class ReadMemoryTool extends MemoryTool
{
    protected string $name = 'leer_memoria';

    protected ?string $description = 'Lee completa una memoria del usuario por su id (el que devuelve buscar_memoria).';

    protected function properties(): array
    {
        return [
            new ToolProperty(name: 'id', type: PropertyType::INTEGER, description: 'El id de la memoria.', required: true),
        ];
    }

    /** @return array<string, mixed>|ToolOutput */
    public function __invoke(int $id): array|ToolOutput
    {
        $memory = $this->memories()->find($id);

        return $memory === null
            ? self::failure('MEMORIA_NO_EXISTE', "No existe la memoria {$id}.")
            : ['memoria' => self::present($memory)];
    }
}
