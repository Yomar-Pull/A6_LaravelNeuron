<?php

namespace Tests;

use App\Models\AiKey;
use App\Models\AiProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Testing\FakeAIProvider;

abstract class TestCase extends BaseTestCase
{
    /** El modelo responde en orden con estos mensajes, sin proveedor real ni llaves. */
    protected function fakeModel(Message ...$responses): FakeAIProvider
    {
        $provider = new FakeAIProvider(...$responses);
        // bind y no instance: el proveedor se pide con la clave del usuario, y con parámetros el
        // contenedor ignora las instancias.
        $this->app->bind(AIProviderInterface::class, fn () => $provider);

        return $provider;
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
        return AiKey::forceCreate(['tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'proveedor' => 'anthropic', 'clave' => $key]);
    }
}
