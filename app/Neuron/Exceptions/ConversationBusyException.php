<?php

namespace App\Neuron\Exceptions;

use RuntimeException;

/**
 * Una conversación responde un mensaje a la vez: dos turnos a la vez harían divergir su historial.
 * Se responde 409 (bootstrap/app.php).
 */
final class ConversationBusyException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('La conversación todavía está respondiendo el mensaje anterior.');
    }
}
