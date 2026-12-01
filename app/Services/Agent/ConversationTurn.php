<?php

namespace App\Services\Agent;

use App\Models\Conversation;
use App\Services\Plans\PlanProposals;
use Closure;
use Generator;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use NeuronAI\Agent\Agent;
use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\Interrupt\Action;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Exceptions\NeuronException;
use NeuronAI\Exceptions\RunInFlightException;
use NeuronAI\Exceptions\WorkflowRefusedException;
use NeuronAI\Workflow\WorkflowStatus;
use Throwable;

/**
 * Un mensaje del usuario dentro de una conversación, o su decisión sobre un plan pendiente. NeuronAI
 * guarda cada paso del turno en nuestras tablas mientras ocurre, y el turno siguiente continúa el hilo.
 *
 * Si el agente pide aprobación, el turno queda en pausa (guardado en `ejecuciones_agente`) y la
 * conversación no acepta mensajes nuevos hasta que el usuario decida; decidir retoma el mismo turno.
 *
 * El lock de la conversación dura todo el turno. Conversaciones distintas no comparten lock, así que
 * corren a la vez.
 */
final readonly class ConversationTurn
{
    public function __construct(private ConversationAgent $agents, private PlanProposals $proposals, private int $lockSeconds) {}
    public function send(Conversation $conversation, string $prompt): TurnResult
    {
        return $this->locked($conversation, fn (Agent $agent) => $agent->chat(new UserMessage($prompt)));
    }
    /**
     * El mismo turno que send(), pero la respuesta llega por partes mientras el modelo la escribe; el
     * generador devuelve el TurnResult al terminar.
     *
     * El lock y el agente se toman al llamar, no al recorrer el generador: una conversación ocupada, en
     * espera de una decisión o sin clave de IA falla antes de que el cliente reciba nada. Recorrerlo
     * hasta el final libera la conversación; si nadie lo recorre, el lock vence solo.
     *
     * @return Generator<int, string, mixed, TurnResult>
     *
     * @throws ConversationBusyException
     * @throws ConversationAwaitingApproval
     * @throws MissingAiKey
     */
    public function stream(Conversation $conversation, string $prompt): Generator
    {
        [$lock, $agent] = $this->acquire($conversation);
        try {
            if ($agent->pendingApprovals() !== []) {
                throw new ConversationAwaitingApproval;
            }
        } catch (Throwable $exception) {
            $lock->release();
            throw $exception;
        }

        return $this->streamed($conversation, $agent, $lock, $prompt);
    }
    /**
     * @param  list<array{id: string, decision: 'aprobar'|'rechazar', motivo?: ?string}>  $decisions
     *
     * @throws NoPendingApproval
     * @throws ValidationException si una decisión no corresponde a nada pendiente
     */
    public function decide(Conversation $conversation, array $decisions): TurnResult
    {
        $result = $this->locked($conversation, function (Agent $agent) use ($decisions) {
            $pending = array_map(fn (Action $action) => $action->id, $agent->pendingApprovals());
            if ($pending === []) {
                throw new NoPendingApproval;
            }
            $payload = [];
            foreach ($decisions as $decision) {
                if (! in_array($decision['id'], $pending, true)) {
                    throw ValidationException::withMessages(['decisiones' => 'Esa aprobación no existe o ya se decidió.']);
                }
                // NeuronAI acepta 'reject' o ['reject', motivo], pero no un motivo null.
                $reason = $decision['motivo'] ?? null;
                $payload[$decision['id']] = match (true) {
                    $decision['decision'] === 'aprobar' => 'approve',
                    $reason === null || $reason === '' => 'reject',
                    default => ['reject', $reason],
                };
            }

            return $agent->submitApprovalDecisions($payload)->run();
        });
        $this->proposals->decided($conversation, $decisions);

        return $result;
    }
    /** @param  Closure(Agent): AgentState  $step */
    private function locked(Conversation $conversation, Closure $step): TurnResult
    {
        [$lock, $agent] = $this->acquire($conversation);
        try {
            try {
                $state = $step($agent);
            } catch (Throwable $exception) {
                throw self::translated($exception);
            }

            return $this->result($conversation, $agent, $state);
        } finally {
            $lock->release();
        }
    }
    /** @return Generator<int, string, mixed, TurnResult> */
    private function streamed(Conversation $conversation, Agent $agent, Lock $lock, string $prompt): Generator
    {
        try {
            try {
                $events = $agent->stream(new UserMessage($prompt));
                $buffer = '';
                $inThinking = false;

                foreach ($events as $event) {
                    if ($event instanceof TextChunk && $event->content !== '') {
                        $buffer .= $event->content;

                        while ($buffer !== '') {
                            if ($inThinking) {
                                $endPos = strpos($buffer, '</thinking>');
                                if ($endPos !== false) {
                                    $buffer = substr($buffer, $endPos + 11);
                                    $inThinking = false;
                                } else {
                                    break;
                                }
                            } else {
                                $startPos = strpos($buffer, '<thinking>');
                                if ($startPos !== false) {
                                    $visible = substr($buffer, 0, $startPos);
                                    if ($visible !== '') {
                                        yield $visible;
                                    }
                                    $buffer = substr($buffer, $startPos + 10);
                                    $inThinking = true;
                                } else {
                                    yield $buffer;
                                    $buffer = '';
                                    break;
                                }
                            }
                        }
                    }
                }

                if ($buffer !== '' && ! $inThinking) {
                    yield $buffer;
                }

                $state = $events->getReturn();
            } catch (Throwable $exception) {
                throw self::translated($exception);
            }

            return $this->result($conversation, $agent, $state);
        } finally {
            $lock->release();
        }
    }
    /**
     * Toma la conversación y arma su agente. Si el agente no se puede armar (falta la clave de IA), la
     * conversación se libera antes de propagar el error.
     *
     * El turno puede durar tanto como su lock: el límite de PHP (max_execution_time, 30 s por defecto)
     * cortaría una respuesta larga, o una clave caída que tarda en fallar antes de pasar a la siguiente.
     *
     * @return array{Lock, Agent}
     */
    private function acquire(Conversation $conversation): array
    {
        $lock = Cache::lock("agente.conversacion.{$conversation->getKey()}", $this->lockSeconds);
        if (! $lock->get()) {
            throw new ConversationBusyException;
        }
        set_time_limit($this->lockSeconds);
        try {
            return [$lock, $this->agents->for($conversation)];
        } catch (Throwable $exception) {
            $lock->release();
            throw $exception;
        }
    }
    /**
     * Los errores de NeuronAI que el cliente entiende: el hilo lo ocupa un turno en pausa (espera una
     * decisión) u otro proceso; cualquier otro fallo del agente se reporta y llega sin detalles.
     */
    private static function translated(Throwable $exception): Throwable
    {
        if ($exception instanceof RunInFlightException) {
            return $exception->status === WorkflowStatus::Suspended ? new ConversationAwaitingApproval : new ConversationBusyException;
        }
        if ($exception instanceof WorkflowRefusedException) {
            return new ConversationBusyException;
        }
        if ($exception instanceof NeuronException) {
            report($exception);

            return new AgentTurnFailed($exception);
        }

        return $exception;
    }
    /** Si el turno quedó en pausa, sus planes quedan anotados y cada aprobación lleva el id del suyo. */
    private function result(Conversation $conversation, Agent $agent, AgentState $state): TurnResult
    {
        $conversation->touch();
        $pending = $state->isInterrupted() ? $agent->pendingApprovals() : [];
        $plans = $this->proposals->record($conversation, $pending);

        return new TurnResult(
            answer: (string) $state->getMessage()?->getContent(),
            messages: array_map(fn (Message $message) => [
                'role' => $message->getRole(),
                'content' => $message->getContent(),
            ], $agent->getChatHistory()->getMessages()),
            pendingApprovals: array_map(fn (Action $action) => [
                'id' => $action->id,
                'herramienta' => $action->name,
                'motivo' => $action->reason,
                'argumentos' => $action->inputs,
                'planId' => ($plans[$action->id] ?? null)?->id,
            ], $pending),
            model: $agent->getProvider()->getModel(),
            fromBackup: $agent->getProvider() instanceof FallbackProvider && $agent->getProvider()->answeredByBackup(),
        );
    }
}
