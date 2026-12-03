<?php

namespace App\Neuron\Exceptions;

use RuntimeException;

/** Se envió una decisión pero la conversación no espera ninguna. Se responde 409 (bootstrap/app.php). */
final class NoPendingApproval extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('La conversación no tiene ninguna aprobación pendiente.');
    }
}
