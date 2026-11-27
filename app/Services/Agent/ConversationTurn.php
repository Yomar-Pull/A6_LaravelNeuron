<?php

namespace App\Services\Agent;

use App\Models\Conversation;
use Illuminate\Support\Facades\Cache;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Exceptions\NeuronException;
use NeuronAI\Exceptions\WorkflowRefusedException;

/**
 * Un mensaje del usuario dentro de una conversación. NeuronAI guarda cada mensaje del turno en
 * `mensajes_agente` mientras ocurre, y el turno siguiente continúa el mismo hilo.
 *
 * El lock de la conversación dura todo el turno. Conversaciones distintas no comparten lock, así que
 * corren a la vez.
 */
final readonly class ConversationTurn
{
    public function __construct(private ConversationAgent $agents, private int $lockSeconds) {}
    public function send(Conversation $conversation, string $prompt): TurnResult
    {
        $lock = Cache::lock("agente.conversacion.{$conversation->getKey()}", $this->lockSeconds);
        if (! $lock->get()) {
            throw new ConversationBusyException;
        }
        try {
            $agent = $this->agents->for($conversation);
            try {
                $state = $agent->chat(new UserMessage($prompt));
            } catch (WorkflowRefusedException $exception) {
                throw $exception;
            } catch (NeuronException $exception) {
                report($exception);
                throw new AgentTurnFailed($exception);
            }
            $conversation->touch();

            return new TurnResult(
                answer: (string) $state->getMessage()?->getContent(),
                messages: array_map(fn (Message $message) => [
                    'role' => $message->getRole(),
                    'content' => $message->getContent(),
                ], $agent->getChatHistory()->getMessages()),
            );
        } finally {
            $lock->release();
        }
    }
}
