<?php

namespace App\Neuron\Exceptions;

use App\Exceptions\ExpectedError;

/** El agente llegó a su límite, en el chat o en una etapa. El mensaje es para el usuario. */
final class AgentLimitReached extends ExpectedError implements StageStopped
{
    public static function steps(int $limit): self
    {
        return new self(422, 'AGENT_STEP_LIMIT', "Se detuvo al agente: llegó a su límite de {$limit} pasos.");
    }

    public static function rejections(int $limit): self
    {
        return new self(422, 'AGENT_REJECTION_LIMIT', "Se detuvo al agente: {$limit} peticiones suyas fueron rechazadas y no logró corregirlas.");
    }

    public static function unauthorized(int $limit): self
    {
        return new self(422, 'AGENT_NOT_AUTHORIZED', "Se detuvo al agente: pidió {$limit} veces algo que no está permitido.");
    }
}
