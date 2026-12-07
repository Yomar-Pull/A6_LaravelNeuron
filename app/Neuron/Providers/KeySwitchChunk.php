<?php

namespace App\Neuron\Providers;

use NeuronAI\Chat\Messages\Stream\Chunks\StreamChunk;

/** Respondió una clave que no es la primera del usuario, con este modelo. No lleva el error: puede traer datos del pedido. */
final class KeySwitchChunk extends StreamChunk
{
    public function __construct(public readonly string $model)
    {
        parent::__construct();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['model' => $this->model];
    }
}
