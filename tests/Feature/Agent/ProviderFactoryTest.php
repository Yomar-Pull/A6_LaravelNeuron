<?php

namespace Tests\Feature\Agent;

use App\Models\AiProvider;
use App\Neuron\Providers\AnthropicProvider;
use App\Neuron\Providers\GeminiProvider;
use App\Neuron\Providers\ProviderFactory;
use LogicException;
use NeuronAI\Providers\Alibaba\DashScopeOpenAI;
use NeuronAI\Providers\Cohere\Cohere;
use NeuronAI\Providers\Deepseek\Deepseek;
use NeuronAI\Providers\HuggingFace\HuggingFace;
use NeuronAI\Providers\Mistral\Mistral;
use NeuronAI\Providers\Ollama\Ollama;
use NeuronAI\Providers\OpenAI\AzureOpenAI;
use NeuronAI\Providers\OpenAI\OpenAI;
use NeuronAI\Providers\OpenAILike;
use NeuronAI\Providers\XAI\Grok;
use NeuronAI\Providers\ZAI\ZAI;
use NeuronAI\Tools\Tool;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionProperty;
use Tests\TestCase;
use Throwable;

/**
 * Cada clave se convierte en el proveedor de NeuronAI de su conector en el catálogo, con el modelo y la
 * URL de la clave o, si no trae, los del proveedor.
 */
class ProviderFactoryTest extends TestCase
{
    private const SECRET = 'sk-clave-secreta-que-no-debe-salir';
    /** @return array<string, array{string, class-string, ?string}> */
    public static function connectors(): array
    {
        return [
            'anthropic' => ['anthropic', AnthropicProvider::class, null],
            'openai' => ['openai', OpenAI::class, null],
            'gemini' => ['gemini', GeminiProvider::class, null],
            'mistral' => ['mistral', Mistral::class, null],
            'deepseek' => ['deepseek', Deepseek::class, null],
            'grok' => ['grok', Grok::class, null],
            'cohere' => ['cohere', Cohere::class, null],
            'huggingface' => ['huggingface', HuggingFace::class, null],
            'zai' => ['zai', ZAI::class, null],
            'alibaba' => ['alibaba', DashScopeOpenAI::class, null],
            'azure_openai' => ['azure_openai', AzureOpenAI::class, 'https://mi-recurso.openai.azure.com'],
            'ollama' => ['ollama', Ollama::class, 'http://localhost:11434/api'],
            'openai_compatible' => ['openai_compatible', OpenAILike::class, 'https://llm.interno.test/v1'],
        ];
    }
    /** @param  class-string  $class */
    #[DataProvider('connectors')]
    public function test_each_connector_gets_its_neuron_class_with_the_model_of_the_provider(string $connector, string $class, ?string $url): void
    {
        $provider = new AiProvider(['nombre' => $connector, 'conector' => $connector, 'modelo' => "modelo-de-{$connector}"]);

        $instance = app(ProviderFactory::class)->make($provider, self::SECRET, $url);

        $this->assertInstanceOf($class, $instance);
        $this->assertSame("modelo-de-{$connector}", $instance->getModel());
    }
    public function test_the_key_can_bring_its_own_model_and_a_provider_its_own_url(): void
    {
        $openrouter = new AiProvider(['nombre' => 'openrouter', 'conector' => 'openai_compatible', 'modelo' => 'modelo-por-defecto', 'url' => 'https://openrouter.ai/api/v1']);

        $byDefault = app(ProviderFactory::class)->make($openrouter, self::SECRET);
        $ownModel = app(ProviderFactory::class)->make($openrouter, self::SECRET, model: 'otro-modelo');

        $this->assertSame('modelo-por-defecto', $byDefault->getModel());
        $this->assertSame('otro-modelo', $ownModel->getModel());
        // La URL del catálogo: el usuario de OpenRouter no tiene que escribirla.
        $this->assertSame('https://openrouter.ai/api/v1', (new ReflectionProperty(OpenAILike::class, 'baseUri'))->getValue($byDefault));
    }
    /**
     * En `parameters` Gemini rechaza con 400 palabras como `additionalProperties`, que usa el esquema
     * de `registrar_plan`: va completo en `parametersJsonSchema`.
     */
    public function test_gemini_gets_the_full_json_schema_of_the_tools(): void
    {
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['stages'], 'properties' => [
            'stages' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'object', 'additionalProperties' => false]],
        ]];
        $tool = new class($schema) extends Tool
        {
            protected string $name = 'registrar_plan';
            protected ?string $description = 'Registra un plan';
            /** @param  array<string, mixed>  $schema */
            public function __construct(private readonly array $schema) {}
            public function getInputSchema(): array
            {
                return $this->schema;
            }
        };
        $gemini = app(ProviderFactory::class)->make(new AiProvider(['nombre' => 'gemini', 'conector' => 'gemini', 'modelo' => 'gemini-de-prueba']), self::SECRET);

        $declaration = (new ReflectionMethod($gemini, 'toolPayloadMapper'))->invoke($gemini)->map([$tool])['functionDeclarations'][0];

        $this->assertSame('registrar_plan', $declaration['name']);
        $this->assertArrayNotHasKey('parameters', $declaration);
        $this->assertSame($schema, json_decode(json_encode($declaration['parametersJsonSchema']), true));
    }
    public function test_without_a_model_or_a_url_it_needs_it_is_a_configuration_error_that_never_shows_the_key(): void
    {
        $cases = [
            new AiProvider(['nombre' => 'openai', 'conector' => 'openai']),
            new AiProvider(['nombre' => 'openai_compatible', 'conector' => 'openai_compatible', 'modelo' => 'gpt-fake']),
        ];

        foreach ($cases as $provider) {
            try {
                app(ProviderFactory::class)->make($provider, self::SECRET);
                $this->fail("Se armó {$provider->nombre} sin su configuración.");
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
