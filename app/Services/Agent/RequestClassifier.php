<?php

namespace App\Services\Agent;

use App\Enums\RequestType;
use App\Models\AgentMessage;
use App\Models\Conversation;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use NeuronAI\Agent\Agent;
use NeuronAI\Chat\History\EloquentMessageStore;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\UserMessage;
use Throwable;

/**
 * Agente de apoyo: dice qué pide un mensaje, para que el agente principal reciba solo lo que necesita.
 * No tiene herramientas y solo se acepta una de sus cuatro palabras. No decide permisos: si el mensaje
 * lo engaña, lo más que cambia es qué herramientas, ya permitidas al usuario, se ofrecen.
 *
 * Si falla, tarda o contesta otra cosa, es Unsure: el agente principal recibe todo.
 */
final readonly class RequestClassifier
{
    private const MESSAGE_CHARS = 4_000;

    private const PREVIOUS_CHARS = 1_500;

    public function __construct(private AiProviders $providers, private string $instructions, private int $timeout) {}

    public function classify(Conversation $conversation, string $prompt): RequestType
    {
        // Un mensaje que no se puede leer entero no se adivina.
        if (Str::length($prompt) > self::MESSAGE_CHARS) {
            return RequestType::Unsure;
        }
        try {
            $answer = Agent::make()
                // Un hilo propio de esta llamada: nada se guarda en la conversación.
                ->setThreadId((string) Str::ulid())
                ->setAiProvider($this->providers->for($conversation->user_id, fn () => TurnStops::requested($conversation->getKey()), $this->timeout))
                ->setInstructions($this->instructions)
                ->chat(new UserMessage(json_encode(
                    ['respuesta_anterior' => self::previousAnswer($conversation), 'mensaje' => $prompt],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
                )))
                ->getMessage();
            $word = Str::lower(trim(ThinkingTags::strip((string) $answer?->getContent()), " \n\r\t.\"'`*"));
            $type = RequestType::tryFrom($word) ?? RequestType::Unsure;
        } catch (Throwable $exception) {
            // Sin el mensaje del error: puede repetir datos del pedido.
            Log::warning('No se pudo clasificar el mensaje; el agente recibe todas sus herramientas.', [
                'conversacion_id' => $conversation->getKey(),
                'error' => $exception::class,
            ]);

            return RequestType::Unsure;
        }
        Log::info('Mensaje clasificado.', ['conversacion_id' => $conversation->getKey(), 'tipo' => $type->value]);

        return $type;
    }

    /** Lo último que dijo el agente: sin eso no se entiende un "sí, hazlo". Se toma el final, donde pregunta. */
    private static function previousAnswer(Conversation $conversation): ?string
    {
        $recent = (new EloquentMessageStore(AgentMessage::class))->loadAll($conversation->getKey(), 4);
        foreach (array_reverse($recent) as $message) {
            if ($message instanceof AssistantMessage && $message->getContent() !== null) {
                return Str::substr($message->getContent(), -self::PREVIOUS_CHARS);
            }
        }

        return null;
    }
}
