<?php

namespace App\Neuron\Exceptions;

use RuntimeException;

/**
 * La conversación está pausada esperando que el usuario apruebe o rechace un plan: un mensaje nuevo
 * no puede empezar otro turno hasta decidirlo. Se responde 409 (bootstrap/app.php).
 */
final class ConversationAwaitingApproval extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('La conversación espera que apruebes o rechaces el plan propuesto.');
    }
}
