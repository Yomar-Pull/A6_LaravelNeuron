<?php

namespace App\Neuron;

use Illuminate\Support\Facades\Cache;

/**
 * El pedido de detener una respuesta (con el id de su conversación) o un plan (con el suyo). Quien trabaja
 * corre en otro proceso, así que el pedido se pasa por el caché (Redis): se mira antes de leer cada evento
 * del modelo y dos veces por segundo mientras corre un comando. Mientras el modelo calla no se mira.
 */
final class StopSignal
{
    /** Alcanza para que lo vea una tarea larga; un turno nuevo borra el suyo antes. */
    private const TTL_SECONDS = 86_400;

    public static function request(string $id): void
    {
        Cache::put(self::key($id), true, self::TTL_SECONDS);
    }

    /** @param  list<string>  $ids  de una vez: toda una empresa suspendida */
    public static function requestMany(array $ids): void
    {
        if ($ids !== []) {
            Cache::putMany(array_fill_keys(array_map(self::key(...), $ids), true), self::TTL_SECONDS);
        }
    }

    public static function requested(string $id): bool
    {
        return Cache::has(self::key($id));
    }

    /** Un turno nuevo no hereda el pedido de detener el anterior. Un plan interrumpido no vuelve a empezar. */
    public static function clear(string $id): void
    {
        Cache::forget(self::key($id));
    }

    private static function key(string $id): string
    {
        return "agente.detener.{$id}";
    }
}
