<?php

namespace App\Services\Agent;

use NeuronAI\Providers\Anthropic\Anthropic;

/**
 * El proveedor Anthropic de NeuronAI con la URL configurable (`AGENT_BASE_URL`), para pasar por un
 * proxy o gateway de LLM. Sin URL, usa la de Anthropic.
 */
final class AnthropicProvider extends Anthropic
{
    public function __construct(string $key, string $model, int $maxTokens, ?string $baseUri = null)
    {
        parent::__construct(key: $key, model: $model, max_tokens: $maxTokens);
        if ($baseUri !== null && $baseUri !== '') {
            $this->baseUri = $baseUri;
        }
    }
}
