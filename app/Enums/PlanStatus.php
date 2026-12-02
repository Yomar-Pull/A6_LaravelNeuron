<?php

namespace App\Enums;

/** registrado (aprobado, todavía sin etapas) → en_curso → completado | fallido | cancelado (lo interrumpió su dueño). */
enum PlanStatus: string
{
    case Registered = 'registrado';
    case Running = 'en_curso';
    case Completed = 'completado';
    case Failed = 'fallido';
    case Cancelled = 'cancelado';
}
