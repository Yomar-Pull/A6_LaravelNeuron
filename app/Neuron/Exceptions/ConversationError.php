<?php

namespace App\Neuron\Exceptions;

use App\Exceptions\ExpectedError;
use Throwable;

/** Por qué una conversación no puede responder ahora. Cada motivo, con su estado HTTP y su código. */
final class ConversationError extends ExpectedError
{
    /** Una conversación responde un mensaje a la vez: dos turnos a la vez harían divergir su historial. */
    public static function busy(): self
    {
        return new self(409, 'CONVERSATION_BUSY', 'La conversación todavía está respondiendo el mensaje anterior.');
    }

    /** Se pidió borrarla, pero su respuesta o una etapa todavía no se detuvo. */
    public static function stillStopping(): self
    {
        return new self(409, 'CONVERSATION_BUSY', 'La conversación todavía se está deteniendo. Intenta borrarla otra vez en unos segundos.');
    }

    /** Está en pausa hasta que el usuario decida un plan: un mensaje nuevo no empieza otro turno. */
    public static function awaitingApproval(): self
    {
        return new self(409, 'AWAITING_APPROVAL', 'La conversación espera que apruebes o rechaces el plan propuesto.');
    }

    /** Se pidió continuar una respuesta, pero ninguna quedó a medias. */
    public static function nothingToResume(): self
    {
        return new self(409, 'NOTHING_TO_RESUME', 'La conversación no tiene ninguna respuesta a medias.');
    }

    /** El usuario detuvo la respuesta. */
    public static function stopped(): self
    {
        return new self(409, 'REPLY_STOPPED', 'Respuesta detenida.');
    }

    /**
     * El agente no pudo completar el turno (proveedor caído, clave inválida…). La causa ya la reportó
     * ConversationTurn; al cliente solo le llega este mensaje.
     */
    public static function failed(Throwable $cause): self
    {
        return new self(502, 'AI_PROVIDER_ERROR', 'El agente no pudo completar la respuesta.', previous: $cause);
    }
}
