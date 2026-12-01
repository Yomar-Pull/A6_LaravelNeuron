<?php

namespace Tests\Feature\Agent;

use App\Services\Agent\AnthropicProvider;
use App\Services\Agent\ProviderFactory;
use LogicException;
use NeuronAI\Providers\Deepseek\Deepseek;
use NeuronAI\Providers\Gemini\Gemini;
use NeuronAI\Providers\Mistral\Mistral;
use NeuronAI\Providers\Ollama\Ollama;
use NeuronAI\Providers\OpenAI\OpenAI;
use NeuronAI\Providers\OpenAILike;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Throwable;

/** T03: cada clave se convierte en el proveedor de NeuronAI de su proveedor, con su modelo configurado. */
class ProviderFactoryTest extends TestCase
{
    private const SECRET = 'sk-clave-secreta-que-no-debe-salir';
    protected function setUp(): void
    {
        parent::setUp();
        config(['agent.providers.models' => [
            'anthropic' => 'claude-fake', 'openai' => 'gpt-fake', 'gemini' => 'gemini-fake', 'mistral' => 'mistral-fake',
            'deepseek' => 'deepseek-fake', 'ollama' => 'llama-fake', 'openai_compatible' => 'compatible-fake',
        ]]);
    }
    /** @return array<string, array{string, class-string, ?string}> */
    public static function providers(): array
    {
        return [
            'anthropic' => ['anthropic', AnthropicProvider::class, null],
            'openai' => ['openai', OpenAI::class, null],
            'gemini' => ['gemini', Gemini::class, null],
            'mistral' => ['mistral', Mistral::class, null],
            'deepseek' => ['deepseek', Deepseek::class, null],
            'ollama' => ['ollama', Ollama::class, 'http://localhost:11434/api'],
            'openai_compatible' => ['openai_compatible', OpenAILike::class, 'https://llm.interno.test/v1'],
        ];
    }
    /** @param  class-string  $class */
    #[DataProvider('providers')]
    public function test_each_provider_gets_its_neuron_class_and_its_model(string $provider, string $class, ?string $url): void
    {
        $instance = app(ProviderFactory::class)->make($provider, self::SECRET, $url);

        $this->assertInstanceOf($class, $instance);
        $this->assertSame(config("agent.providers.models.{$provider}"), $instance->getModel());
    }
    public function test_a_provider_without_a_model_or_a_url_it_needs_is_a_configuration_error_that_never_shows_the_key(): void
    {
        config(['agent.providers.models.openai' => null]);

        foreach ([['openai', null], ['openai_compatible', null]] as [$provider, $url]) {
            try {
                app(ProviderFactory::class)->make($provider, self::SECRET, $url);
                $this->fail("Se armó {$provider} sin su configuración.");
            } catch (LogicException $exception) {
                $this->assertStringNotContainsString(self::SECRET, self::described($exception));
            }
        }
    }
    /** El mensaje y la traza completa, con los argumentos de cada llamada, como los vería un log. */
    private static function described(Throwable $exception): string
    {
        return $exception->getMessage().print_r($exception->getTrace(), true);
    }
}
