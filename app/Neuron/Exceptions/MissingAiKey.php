<?php

namespace App\Neuron\Exceptions;

use RuntimeException;

/** El usuario no configuró su clave de IA: no se llama al modelo con ninguna otra. */
final class MissingAiKey extends RuntimeException implements StageStopped
{
    public function __construct()
    {
        parent::__construct('Configura tu clave de IA antes de usar el agente.');
    }
}
