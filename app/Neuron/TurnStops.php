<?php

namespace App\Neuron;

use Illuminate\Support\Facades\Cache;

/**
 * El pedido de detener la respuesta de una conversación. Llega en otra petición HTTP, así que se pasa
 * por el caché; NeuronAI lo mira antes de leer cada evento del modelo (StoppableHttpClient).
 */
final class TurnStops
{
    public static function request(string $conversationId): void
    {
        Cache::put(self::key($conversationId), true, 600);
    }

    public static function requested(string $conversationId): bool
    {
        return Cache::has(self::key($conversationId));
    }

    /** Un turno nuevo no hereda el pedido de detener el anterior. */
    public static function clear(string $conversationId): void
    {
        Cache::forget(self::key($conversationId));
    }

    private static function key(string $conversationId): string
    {
        return "agente.detener.{$conversationId}";
    }
}
