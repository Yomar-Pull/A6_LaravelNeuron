<?php

namespace App\Neuron\Exceptions;

use RuntimeException;

/**
 * Quien pidió el plan ya no está activo o perdió el agente o el repositorio de la etapa: la etapa se
 * detiene sin ejecutar nada y sin reintentos, porque el modelo no puede corregir un permiso.
 */
final class StagePermissionRevoked extends RuntimeException implements StageStopped
{
    public function __construct()
    {
        parent::__construct('Quien pidió el plan ya no tiene permiso para el agente o el repositorio de esta etapa.');
    }
}
