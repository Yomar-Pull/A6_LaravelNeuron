<?php

namespace App\Neuron\Providers;

use NeuronAI\Chat\Messages\Stream\Chunks\StreamChunk;

/** Una clave falló y el agente pasa a la siguiente. No lleva el error: puede traer datos del pedido. */
final class KeySwitchChunk extends StreamChunk
{
    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [];
    }
}
