<?php

namespace App\Neuron\Providers;

use NeuronAI\Providers\Gemini\Gemini;
use NeuronAI\Providers\Gemini\ToolMapper;
use NeuronAI\Providers\ToolMapperInterface;
use NeuronAI\Tools\ToolInterface;

/**
 * El Gemini de NeuronAI, pero las herramientas van con su esquema JSON completo.
 *
 * NeuronAI manda el esquema en `parameters`, que en Gemini es un subconjunto de OpenAPI: rechaza con
 * 400 palabras como `additionalProperties`, que usa el esquema de `registrar_plan`. En
 * `parametersJsonSchema` Gemini acepta JSON Schema completo, así que el esquema llega igual que a los
 * demás proveedores.
 */
final class GeminiProvider extends Gemini
{
    // La clave no aparece en las trazas de error (los argumentos se muestran como SensitiveParameterValue).
    public function __construct(#[\SensitiveParameter] string $key, string $model, ?string $baseUri = null)
    {
        // Pide el resumen de lo que piensa el modelo; los que no piensan no mandan nada.
        $parameters = config('agent.model.gemini_thoughts') ? ['generationConfig' => ['thinkingConfig' => ['includeThoughts' => true]]] : [];
        $baseUri === null ? parent::__construct($key, $model, $parameters) : parent::__construct($key, $model, $parameters, baseUri: $baseUri);
    }
    protected function toolPayloadMapper(): ToolMapperInterface
    {
        return $this->toolPayloadMapper ??= new class extends ToolMapper
        {
            protected function mapTool(ToolInterface $tool): array
            {
                $payload = parent::mapTool($tool);
                unset($payload['parameters']);

                return ['parametersJsonSchema' => (object) $tool->getInputSchema()] + $payload;
            }
        };
    }
}
