<?php

namespace App\Neuron\Exceptions;

use RuntimeException;

/**
 * La etapa no se pudo hacer: lo dijo el agente (`no_completada`) o falta algo que el agente no puede
 * resolver. Falla sin reintentos, y las que dependen de ella no empiezan. El mensaje es para el usuario.
 */
final class StageNotCompleted extends RuntimeException implements StageStopped
{
    public static function repositoryMissing(): self
    {
        return new self('No se pudo hacer: la carpeta del repositorio no está en este servidor.');
    }
}
