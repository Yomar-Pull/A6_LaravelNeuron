<?php

namespace App\Neuron\Exceptions;

use RuntimeException;

/** Quien pidió el plan ya no está activo (o su tenant): sus etapas no llaman al modelo con su clave. */
final class InactiveRequester extends RuntimeException implements StageStopped
{
    public function __construct()
    {
        parent::__construct('Quien pidió el plan ya no está activo en este tenant.');
    }
}
