<?php

namespace App\Enums;

/**
 * pendiente → encolada → en_curso → completada | fallida. Si falla y le quedan intentos, pasa a
 * `reintentando` y vuelve a en_curso. Una etapa pendiente se cancela si otra del
 * plan falla; si el dueño interrumpe el plan, se cancelan todas las que no terminaron. Pasar a `encolada` es atómico: así cada etapa se encola una sola vez.
 */
enum StageStatus: string
{
    case Pending = 'pendiente';
    case Queued = 'encolada';
    case Running = 'en_curso';
    case Retrying = 'reintentando';
    case Completed = 'completada';
    case Failed = 'fallida';
    case Cancelled = 'cancelada';
    public function isFinished(): bool
    {
        return in_array($this, [self::Completed, self::Failed, self::Cancelled], true);
    }
}
