<?php

namespace App\Neuron\Exceptions;

use RuntimeException;
use Throwable;

/**
 * El agente no pudo completar el turno (proveedor caído, llave inválida…). El detalle queda en el log
 * por la excepción anterior; al cliente solo le llega el motivo, con un 502 (bootstrap/app.php).
 */
final class AgentTurnFailed extends RuntimeException
{
    public function __construct(Throwable $previous)
    {
        parent::__construct('El agente no pudo completar la respuesta.', previous: $previous);
    }
}
