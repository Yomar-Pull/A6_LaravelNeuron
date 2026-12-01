<?php

namespace App\Enums;

/** pendiente → aprobado | rechazado. Lo que pasa después de aprobarlo lo dice su ExecutionPlan. */
enum PlanProposalStatus: string
{
    case Pending = 'pendiente';
    case Approved = 'aprobado';
    case Rejected = 'rechazado';
}
