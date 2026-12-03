<?php

namespace Tests;

use App\Models\AiKey;
use App\Models\AiProvider;
use App\Models\User;
use App\Neuron\Providers\ProviderFactory;
use Closure;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Testing\FakeAIProvider;
use Tests\Support\FakeProviderFactory;

abstract class TestCase extends BaseTestCase
{
    /** El modelo responde en orden con estos mensajes, sin proveedor real ni llaves. */
    protected function fakeModel(Message ...$responses): FakeAIProvider
    {
        $provider = new FakeAIProvider(...$responses);
        $this->fakeProviders(fn () => $provider);

        return $provider;
    }

    /**
     * El proveedor que responde por cada clave de IA.
     *
     * @param  Closure(AiKey): AIProviderInterface  $provider
     */
    protected function fakeProviders(Closure $provider): void
    {
        $this->app->instance(ProviderFactory::class, new FakeProviderFactory($provider));
    }

    /** Habilita esos proveedores del catálogo, con un modelo de prueba si no tienen (la migración solo habilita anthropic). */
    protected function enableProviders(string ...$names): void
    {
        AiProvider::query()->whereIn('nombre', $names)->whereNull('modelo')->update(['modelo' => 'modelo-de-prueba']);
        AiProvider::query()->whereIn('nombre', $names)->update(['habilitado' => true]);
    }
    /** El usuario configura su clave de IA (nunca una real en los tests). */
    protected function giveAiKey(User $user, string $key = 'clave-de-prueba-0000000000'): AiKey
    {
        return AiKey::forceCreate(['user_id' => $user->id, 'proveedor' => 'anthropic', 'clave' => $key]);
    }
}
