<?php

namespace App\Services\Agent;

use RuntimeException;

/** El usuario detuvo la respuesta. */
final class TurnStopped extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Respuesta detenida.');
    }
}
