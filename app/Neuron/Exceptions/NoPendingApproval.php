<?php

namespace App\Neuron\Exceptions;

use App\Exceptions\ExpectedError;

/** Se envió una decisión pero la conversación no espera ninguna. PlanController la atrapa por su tipo. */
final class NoPendingApproval extends ExpectedError
{
    public static function make(): self
    {
        return new self(409, 'CONFLICT', 'La conversación no tiene ninguna aprobación pendiente.');
    }
}
