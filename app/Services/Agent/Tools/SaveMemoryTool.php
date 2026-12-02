<?php

namespace App\Services\Agent\Tools;

use App\Models\Memory;
use Illuminate\Support\Str;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Tools\ToolProperty;

/**
 * `guardar_memoria`: guarda un dato que el usuario pidió recordar ("recuerda que…") para sus próximas
 * conversaciones. Repetir el mismo dato no lo duplica.
 */
final class SaveMemoryTool extends MemoryTool
{
    public const MAX_LENGTH = 500;

    protected string $name = 'guardar_memoria';

    protected ?string $description = 'Guarda un dato que el usuario te pidió recordar (por ejemplo "recuerda que…"), para sus próximas conversaciones. Úsala solo cuando el usuario lo pida y confirma lo que guardaste.';

    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'contenido',
                type: PropertyType::STRING,
                description: 'El dato a recordar, en una frase clara y autocontenida (máximo '.self::MAX_LENGTH.' caracteres).',
                required: true,
            ),
            $this->repositoryProperty('El repositorio al que se refiere el dato. Omítelo si es general.'),
        ];
    }

    /** @return array<string, mixed>|ToolOutput */
    public function __invoke(string $contenido, ?string $repositorio = null): array|ToolOutput
    {
        $content = Str::squish($contenido);
        if ($content === '' || mb_strlen($content) > self::MAX_LENGTH) {
            return self::failure('MEMORIA_INVALIDA', 'La memoria debe tener entre 1 y '.self::MAX_LENGTH.' caracteres.');
        }
        if (! $this->allowsRepository($repositorio)) {
            return self::failure('REPOSITORIO_NO_AUTORIZADO', "El usuario no tiene el repositorio \"{$repositorio}\".");
        }

        $memory = $this->memories()->where('repositorio', $repositorio)->where('contenido', $content)->first()
            ?? Memory::forceCreate([
                'user_id' => $this->context->userId,
                'repositorio' => $repositorio,
                'contenido' => $content,
                'conversacion_id' => $this->context->conversationId,
            ]);

        return ['guardada' => true, 'memoria' => self::present($memory)];
    }
}
