<?php

namespace App\Neuron\Exceptions;

use RuntimeException;

/** Se pidió continuar una respuesta, pero ninguna quedó a medias. Se responde 409 (ApiError). */
final class NothingToResume extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('La conversación no tiene ninguna respuesta a medias.');
    }
}
