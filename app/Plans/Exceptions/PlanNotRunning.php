<?php

namespace App\Plans\Exceptions;

use RuntimeException;

/** El plan no está corriendo, así que no hay nada que interrumpir: 409 PLAN_NOT_RUNNING (ApiError). */
final class PlanNotRunning extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Este plan no está corriendo: ya no se puede interrumpir.');
    }
}
