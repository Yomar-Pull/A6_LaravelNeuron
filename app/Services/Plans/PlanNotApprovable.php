<?php

namespace App\Services\Plans;

use RuntimeException;

/**
 * El plan ya no cabe en los permisos del usuario (se los quitaron mientras esperaba): no se puede
 * aprobar. 403 PLAN_NOT_APPROVABLE (FrontendError) con el motivo de la validación en `details`.
 */
final class PlanNotApprovable extends RuntimeException
{
    /** @param  array<string, mixed>  $details */
    public function __construct(string $message, public readonly array $details)
    {
        parent::__construct($message);
    }
    public static function because(PlanRejected $rejection): self
    {
        return new self($rejection->getMessage(), ['code' => $rejection->errorCode, ...($rejection->details ?? [])]);
    }
}
