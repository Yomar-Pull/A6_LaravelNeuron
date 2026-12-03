<?php

namespace App\Plans\Exceptions;

use App\Exceptions\ExpectedError;

/** Por qué no se puede aprobar, rechazar o interrumpir un plan. Cada motivo, con su estado HTTP y su código. */
final class PlanError extends ExpectedError
{
    /** Ya se aprobó o se rechazó. */
    public static function notPending(): self
    {
        return new self(409, 'PLAN_NOT_PENDING', 'Este plan ya no está pendiente de aprobación.');
    }

    /** No está corriendo, así que no hay nada que interrumpir. */
    public static function notRunning(): self
    {
        return new self(409, 'PLAN_NOT_RUNNING', 'Este plan no está corriendo: ya no se puede interrumpir.');
    }

    /** Ya no cabe en los permisos del usuario (se los quitaron mientras esperaba); `details` trae el motivo. */
    public static function notApprovable(PlanRejected $rejection): self
    {
        return new self(403, 'PLAN_NOT_APPROVABLE', $rejection->getMessage(), ['code' => $rejection->errorCode, ...($rejection->details ?? [])]);
    }
}
