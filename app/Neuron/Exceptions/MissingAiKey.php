<?php

namespace App\Neuron\Exceptions;

use App\Exceptions\ExpectedError;

/**
 * El usuario no configuró su clave de IA: no se llama al modelo con ninguna otra. En el chat es un error
 * para el usuario; en una etapa, además, la detiene sin reintentos.
 */
final class MissingAiKey extends ExpectedError implements StageStopped
{
    public static function make(): self
    {
        return new self(422, 'NO_AI_CREDENTIALS', 'Configura tu clave de IA antes de usar el agente.');
    }
}
