<?php

namespace App\Services\Plans;

use RuntimeException;

/** El plan ya se aprobó o se rechazó: 409 PLAN_NOT_PENDING (FrontendError). */
final class PlanNotPending extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Este plan ya no está pendiente de aprobación.');
    }
}
