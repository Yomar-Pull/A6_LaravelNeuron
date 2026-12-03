<?php

namespace App\Neuron\Exceptions;

use RuntimeException;

/**
 * Lo que detiene una etapa sin reintentos, porque reintentar daría lo mismo. Las etapas que dependen de
 * ella no empiezan. El mensaje es para el usuario: queda en `etapas_ejecucion.error`.
 */
final class StageError extends RuntimeException implements StageStopped
{
    /** Lo dijo el propio agente con `no_completada`. */
    public static function notCompleted(string $reason): self
    {
        return new self($reason);
    }

    /** El modelo no lo puede resolver. */
    public static function repositoryMissing(): self
    {
        return new self('No se pudo hacer: la carpeta del repositorio no está en este servidor.');
    }

    /** Interrumpieron el plan mientras la etapa ejecutaba un comando: el comando se detuvo. */
    public static function interrupted(): self
    {
        return new self('El plan fue interrumpido.');
    }

    /** Quien pidió el plan perdió el agente o el repositorio de la etapa: el modelo no puede corregir un permiso. */
    public static function permissionRevoked(): self
    {
        return new self('Quien pidió el plan ya no tiene permiso para el agente o el repositorio de esta etapa.');
    }

    /** Quien pidió el plan ya no está activo (o su tenant): sus etapas no llaman al modelo con su clave. */
    public static function inactiveRequester(): self
    {
        return new self('Quien pidió el plan ya no está activo en este tenant.');
    }
}
