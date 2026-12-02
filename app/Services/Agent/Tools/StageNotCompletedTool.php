<?php

namespace App\Services\Agent\Tools;

use App\Services\Agent\StageNotCompleted;
use Illuminate\Support\Str;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;

/** `no_completada`: el agente dice que no pudo hacer su etapa. La termina como fallida, con su motivo. */
final class StageNotCompletedTool extends Tool
{
    /** Lo que cabe en `etapas_ejecucion.error`. */
    private const REASON_LENGTH = 500;

    public function __construct()
    {
        $this->name = 'no_completada';
        $this->description = 'Termina la etapa como no completada. Úsala si no pudiste hacer toda la tarea; no respondas con texto en su lugar.';
    }

    protected function properties(): array
    {
        return [ToolProperty::make(name: 'motivo', type: PropertyType::STRING, description: 'Qué faltó y qué alcanzaste a hacer, en pocas frases y para el usuario.', required: true)];
    }

    /** @throws StageNotCompleted */
    public function __invoke(string $motivo): never
    {
        $motivo = trim($motivo);

        throw new StageNotCompleted($motivo === '' ? 'El agente no pudo hacer la tarea y no dijo por qué.' : Str::limit($motivo, self::REASON_LENGTH - 3));
    }
}
