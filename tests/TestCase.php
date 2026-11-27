<?php

namespace Tests;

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
        $this->app->instance(AIProviderInterface::class, $provider);

        return $provider;
    }
}
