<?php

namespace Tests\Support;

use App\Models\AiKey;
use App\Neuron\Providers\ProviderFactory;
use Closure;
use NeuronAI\Providers\AIProviderInterface;

/** Cambia solo el proveedor de cada clave: las claves del usuario, el respaldo y el agente son los reales. */
final class FakeProviderFactory extends ProviderFactory
{
    /** @param  Closure(AiKey): AIProviderInterface  $provider */
    public function __construct(private readonly Closure $provider) {}

    public function forKey(AiKey $key): AIProviderInterface
    {
        return ($this->provider)($key);
    }
}
