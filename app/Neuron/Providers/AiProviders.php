<?php

namespace App\Neuron\Providers;

use App\Models\AiKey;
use App\Neuron\Exceptions\MissingAiKey;
use Closure;
use Illuminate\Contracts\Container\Container;
use NeuronAI\Providers\AIProviderInterface;

/**
 * El proveedor de IA de un usuario, con SUS claves: las usables en orden, unidas en un FallbackProvider
 * que pasa a la siguiente si un proveedor falla. Se crea uno nuevo por agente: un mismo worker corre
 * una tras otra etapas de usuarios distintos, y ninguna reusa el proveedor ni las claves de la anterior.
 * Las claves se buscan en la base de la empresa y solo las del usuario indicado.
 */
final readonly class AiProviders
{
    public function __construct(private Container $container) {}
    /**
     * @param  (Closure(): bool)|null  $shouldStop  si el usuario detuvo la respuesta o interrumpió el plan
     *
     * @throws MissingAiKey si el usuario no tiene ninguna clave usable
     */
    public function for(int $userId, ?Closure $shouldStop = null): AIProviderInterface
    {
        $keys = AiKey::query()->where('user_id', $userId)->usable()->with('provider')->get();
        if ($keys->isEmpty()) {
            throw MissingAiKey::make();
        }

        // Se pasa el modelo y no la clave: así la clave descifrada no queda en los argumentos del contenedor.
        $provider = new FallbackProvider(
            $keys->map(fn (AiKey $key) => [$key->id, $this->container->make(AIProviderInterface::class, ['aiKey' => $key])])->all(),
            fn (int $keyId) => AiKey::query()->whereKey($keyId)->where('user_id', $userId)->update(['invalida' => true]),
            $shouldStop,
        );

        return $provider->setHttpClient(new AiHttpClient(config('agent.silence_seconds'), $shouldStop));
    }
}
