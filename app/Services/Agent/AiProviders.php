<?php

namespace App\Services\Agent;

use App\Models\AiKey;
use Illuminate\Contracts\Container\Container;
use NeuronAI\Providers\AIProviderInterface;

/**
 * El proveedor de IA de un usuario, con SU clave. Se crea uno nuevo por agente: en el worker asíncrono
 * corren a la vez etapas de varios usuarios en el mismo proceso, y ninguna comparte proveedor ni clave
 * con otra. La clave se busca en el tenant del contexto.
 */
final readonly class AiProviders
{
    public function __construct(private Container $container, private string $provider) {}
    /** @throws MissingAiKey */
    public function for(int $userId): AIProviderInterface
    {
        $key = AiKey::query()->where('user_id', $userId)->where('proveedor', $this->provider)->first()?->clave;

        return $this->container->make(AIProviderInterface::class, ['key' => $key ?? throw new MissingAiKey]);
    }
}
