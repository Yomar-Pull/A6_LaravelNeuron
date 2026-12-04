<?php

namespace App\Neuron\Middleware;

use NeuronAI\Agent\Middleware\Summarization;
use NeuronAI\Chat\Messages\ContentBlocks\ContentBlockInterface;
use NeuronAI\Chat\Messages\ContentBlocks\ReasoningContent;
use NeuronAI\Chat\Messages\Message;

/**
 * El resumen de NeuronAI, sin el pensamiento del modelo en los mensajes que conserva.
 *
 * Claude firma cada bloque de pensamiento contra todo lo que había antes en la conversación. El resumen
 * cambia ese principio, así que el pensamiento de los mensajes conservados deja de ser válido y Claude
 * rechaza el pedido siguiente (400, "bound to a different conversation"). Su documentación indica quitar
 * esos bloques y dejar el resto. El texto, las herramientas y sus resultados no cambian.
 *
 * Si NeuronAI lo resuelve en su Summarization, esta clase sobra.
 */
final class SummarizationWithoutReasoning extends Summarization
{
    /**
     * Por aquí pasan los mensajes que se conservan, antes de guardarse.
     *
     * @param  Message[]  $messages
     * @return Message[]
     */
    protected function discountSummarizedTokens(array $messages): array
    {
        return array_map(static function (Message $message): Message {
            // Una copia: quien llamó puede seguir usando el mensaje original.
            $kept = clone $message;

            return $kept
                ->setContents(array_filter(
                    $kept->getContentBlocks(),
                    static fn (ContentBlockInterface $block): bool => ! $block instanceof ReasoningContent,
                ))
                ->addMetadata('anthropic_redacted_thinking', []);
        }, parent::discountSummarizedTokens($messages));
    }
}
