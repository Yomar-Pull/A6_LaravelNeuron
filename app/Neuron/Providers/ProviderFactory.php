<?php

namespace App\Neuron\Providers;

use App\Models\AiKey;
use App\Models\AiProvider;
use LogicException;
use NeuronAI\Providers\AIProviderInterface;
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

/**
 * Arma el proveedor de NeuronAI de una clave a partir de su proveedor en el catálogo (proveedores_ia):
 * el conector dice qué clase usar; el modelo y la URL son los de la clave o, si no trae, los del
 * proveedor. Para Anthropic sin URL en el catálogo se usa AGENT_BASE_URL (un proxy o un servidor falso).
 *
 * AWS Bedrock no está: no usa una clave de API sino credenciales de IAM y el SDK de AWS.
 */
class ProviderFactory
{
    /** Los conectores de NeuronAI que esta clase sabe armar. */
    public const CONNECTORS = [
        'anthropic', 'openai', 'gemini', 'mistral', 'deepseek', 'grok', 'cohere', 'huggingface', 'zai',
        'alibaba', 'azure_openai', 'ollama', 'openai_compatible',
    ];

    /** El proveedor de esa clave. Se recibe el modelo y no la clave: así la clave descifrada no pasa como argumento. */
    public function forKey(AiKey $key): AIProviderInterface
    {
        $provider = $key->provider ?? throw new LogicException("El proveedor {$key->proveedor} no está en el catálogo.");

        // Una URL guardada antes en una clave que no la necesita no se usa.
        return $this->make($provider, (string) $key->clave, $provider->needsKeyUrl() ? $key->url : null, $key->modelo);
    }

    // La clave no aparece en las trazas de error (los argumentos se muestran como SensitiveParameterValue).
    public function make(AiProvider $provider, #[\SensitiveParameter] string $key, ?string $url = null, ?string $model = null): AIProviderInterface
    {
        $model = self::filled($model) ?? self::filled($provider->modelo)
            ?? throw new LogicException("El proveedor {$provider->nombre} no tiene modelo: configúralo con php artisan ia:proveedores.");
        $url = self::filled($url) ?? self::filled($provider->url);
        if ($url === null && in_array($provider->conector, ['ollama', 'openai_compatible', 'azure_openai'], true)) {
            throw new LogicException("Una clave de {$provider->nombre} necesita la URL de su servidor.");
        }

        return match ($provider->conector) {
            'anthropic' => new AnthropicProvider($key, $model, config('agent.model.max_tokens'), $url ?? config('agent.model.base_url')),
            'openai' => new OpenAI($key, $model),
            // Con el esquema de las herramientas completo (ver GeminiProvider).
            'gemini' => new GeminiProvider($key, $model, $url),
            'mistral' => new Mistral($key, $model),
            'deepseek' => new Deepseek($key, $model),
            'grok' => new Grok($key, $model),
            'cohere' => $url === null ? new Cohere($key, $model) : new Cohere($key, $model, baseUri: $url),
            'huggingface' => new HuggingFace($key, $model),
            'zai' => $url === null ? new ZAI($key, $model) : new ZAI($key, $model, baseUri: $url),
            'alibaba' => $url === null ? new DashScopeOpenAI($key, $model) : new DashScopeOpenAI($key, $model, baseUri: $url),
            // La URL es el endpoint del recurso de Azure.
            'azure_openai' => new AzureOpenAI($key, $url, $model),
            // Ollama no usa clave: la URL apunta al servidor.
            'ollama' => new Ollama($url, $model),
            'openai_compatible' => new OpenAILike($url, $key, $model),
            default => throw new LogicException("Conector de IA desconocido: {$provider->conector}."),
        };
    }
    private static function filled(?string $value): ?string
    {
        return $value === null || trim($value) === '' ? null : $value;
    }
}
