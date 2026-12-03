<?php

namespace App\Neuron\Exceptions;

use RuntimeException;

/** Interrumpieron el plan mientras la etapa ejecutaba un comando: el comando se detuvo y la etapa no sigue. */
final class StageInterrupted extends RuntimeException implements StageStopped
{
    public function __construct()
    {
        parent::__construct('El plan fue interrumpido.');
    }
}
