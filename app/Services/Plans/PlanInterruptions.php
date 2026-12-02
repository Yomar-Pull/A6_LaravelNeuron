<?php

namespace App\Services\Plans;

use Illuminate\Support\Facades\Cache;

/**
 * El aviso de que un plan fue interrumpido, para las etapas que están corriendo en otros procesos. Cada
 * una lo mira dos veces por segundo mientras espera al modelo o a un comando: por eso va en el caché
 * (Redis) y no es una consulta a la base. La base sigue siendo la verdad: RunStageJob confirma ahí que la
 * etapa quedó cancelada.
 */
final class PlanInterruptions
{
    /** Se llama con el plan ya cancelado en la base. Dura más que el intento más largo de una etapa. */
    public static function announce(string $planId): void
    {
        Cache::put(self::key($planId), true, (int) config('agent.lease_seconds') + 60);
    }

    public static function announced(string $planId): bool
    {
        return Cache::has(self::key($planId));
    }

    private static function key(string $planId): string
    {
        return "plan.interrumpido.{$planId}";
    }
}
