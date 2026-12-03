<?php

namespace App\Neuron\Providers;

use NeuronAI\Providers\Anthropic\Anthropic;

/**
 * El proveedor Anthropic de NeuronAI con la URL configurable (`AGENT_BASE_URL`), para pasar por un
 * proxy o gateway de LLM. Sin URL, usa la de Anthropic.
 */
final class AnthropicProvider extends Anthropic
{
    // La clave no aparece en las trazas de error (los argumentos se muestran como SensitiveParameterValue).
    public function __construct(#[\SensitiveParameter] string $key, string $model, int $maxTokens, ?string $baseUri = null)
    {
        parent::__construct(key: $key, model: $model, max_tokens: $maxTokens);
        if ($baseUri !== null && $baseUri !== '') {
            $this->baseUri = $baseUri;
        }
    }
}
