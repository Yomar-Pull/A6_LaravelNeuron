<?php

namespace App\Neuron\Exceptions;

use RuntimeException;

/** El agente llegó a su límite. El mensaje es para el usuario. */
final class AgentLimitReached extends RuntimeException implements StageStopped
{
    private function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public static function steps(int $limit): self
    {
        return new self('AGENT_STEP_LIMIT', "Se detuvo al agente: llegó a su límite de {$limit} pasos.");
    }

    public static function rejections(int $limit): self
    {
        return new self('AGENT_REJECTION_LIMIT', "Se detuvo al agente: {$limit} peticiones suyas fueron rechazadas y no logró corregirlas.");
    }

    public static function unauthorized(int $limit): self
    {
        return new self('AGENT_NOT_AUTHORIZED', "Se detuvo al agente: pidió {$limit} veces algo que no está permitido.");
    }
}
