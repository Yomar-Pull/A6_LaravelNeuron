<?php

namespace App\Services\Agent;

use LogicException;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Providers\Deepseek\Deepseek;
use NeuronAI\Providers\Gemini\Gemini;
use NeuronAI\Providers\Mistral\Mistral;
use NeuronAI\Providers\Ollama\Ollama;
use NeuronAI\Providers\OpenAI\OpenAI;
use NeuronAI\Providers\OpenAILike;

/**
 * Arma el proveedor de NeuronAI de una clave: el de su proveedor, con el modelo configurado para él
 * (config/agent.php) y, en Ollama y las APIs compatibles con OpenAI, con la URL de la clave.
 */
final readonly class ProviderFactory
{
    /** Los proveedores que esta clase sabe armar. */
    public const PROVIDERS = ['anthropic', 'openai', 'gemini', 'mistral', 'deepseek', 'ollama', 'openai_compatible'];
    /** Los que necesitan la URL de su servidor en la clave. */
    public const NEED_URL = ['ollama', 'openai_compatible'];

    // La clave no aparece en las trazas de error (los argumentos se muestran como SensitiveParameterValue).
    public function make(string $provider, #[\SensitiveParameter] string $key, ?string $url = null): AIProviderInterface
    {
        $model = config("agent.providers.models.{$provider}")
            ?? throw new LogicException("El proveedor {$provider} no tiene modelo configurado (config/agent.php).");
        if (in_array($provider, self::NEED_URL, true) && ($url === null || $url === '')) {
            throw new LogicException("Una clave de {$provider} necesita la URL de su servidor.");
        }

        return match ($provider) {
            'anthropic' => new AnthropicProvider($key, $model, config('agent.model.max_tokens'), config('agent.model.base_url')),
            'openai' => new OpenAI($key, $model),
            'gemini' => new Gemini($key, $model),
            'mistral' => new Mistral($key, $model),
            'deepseek' => new Deepseek($key, $model),
            // Ollama no usa clave: la URL apunta al servidor del usuario.
            'ollama' => new Ollama($url, $model),
            'openai_compatible' => new OpenAILike($url, $key, $model),
            default => throw new LogicException("Proveedor de IA desconocido: {$provider}."),
        };
    }
}
