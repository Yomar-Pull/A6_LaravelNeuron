<?php

namespace App\Services\Agent;

use App\Jobs\SummarizeConversationJob;
use App\Models\Conversation;
use App\Services\Plans\PlanProposals;
use Closure;
use Generator;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use NeuronAI\Agent\Agent;
use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\Interrupt\Action;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\Stream\Chunks\ReasoningChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\ToolResultChunk;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Exceptions\NeuronException;
use NeuronAI\Exceptions\RunInFlightException;
use NeuronAI\Exceptions\WorkflowRefusedException;
use NeuronAI\Tools\ApprovalState;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Workflow\Executor\ExecutionRequest;
use NeuronAI\Workflow\WorkflowStatus;
use Throwable;

/**
 * Un mensaje del usuario dentro de una conversación, o su decisión sobre un plan pendiente. NeuronAI
 * guarda cada paso del turno en nuestras tablas mientras ocurre, y el turno siguiente continúa el hilo.
 *
 * Si el agente pide aprobación, el turno queda en pausa (guardado en `ejecuciones_agente`) hasta que el
 * usuario decida; decidir retoma el mismo turno. Escribir otro mensaje también decide: descarta el plan
 * y el agente recibe el mensaje como indicación para replantearlo. Un mensaje nunca aprueba.
 *
 * Si el modelo falla o el proceso muere a mitad del turno, resume() lo continúa desde su último paso
 * guardado, sin repetir el mensaje ni las herramientas que ya corrieron.
 *
 * El lock de la conversación dura todo el turno. Conversaciones distintas no comparten lock, así que
 * corren a la vez.
 */
final readonly class ConversationTurn
{
    public function __construct(
        private ConversationAgent $agents,
        private PlanProposals $proposals,
        private int $lockSeconds,
        private ?RequestClassifier $classifier,
        private bool $summarizes,
    ) {}
    /**
     * La respuesta llega por partes mientras el modelo la escribe; el generador devuelve el TurnResult
     * al terminar.
     *
     * El lock y el agente se toman al llamar, no al recorrer el generador: una conversación ocupada o sin
     * clave de IA falla antes de que el cliente reciba nada. Recorrerlo hasta el final libera la
     * conversación; si nadie lo recorre, el lock vence solo.
     *
     * @return Generator<int, array{string, array<string, mixed>}, mixed, TurnResult>
     *
     * @throws ConversationBusyException
     * @throws MissingAiKey
     */
    public function stream(Conversation $conversation, string $prompt): Generator
    {
        [$lock, $agent] = $this->acquire($conversation);

        return $this->streamed($conversation, $agent, $lock, function () use ($conversation, $agent, $prompt) {
            $pending = $agent->pendingApprovals();
            if ($pending === []) {
                if ($this->classifier !== null) {
                    $this->agents->focus($agent, $conversation, $this->classifier->classify($conversation, $prompt));
                }

                return yield from $agent->stream(new UserMessage($prompt));
            }
            try {
                return yield from $this->answered($agent, $pending, $prompt);
            } finally {
                $this->settle($conversation, $agent, array_map(
                    // La columna admite 1000 caracteres; el mensaje completo queda en el historial.
                    fn (Action $action) => ['id' => $action->id, 'decision' => 'rechazar', 'motivo' => Str::limit($prompt, 990)],
                    $pending,
                ));
            }
        });
    }

    /**
     * Continúa el turno que quedó a medias. Lo que se alcanzó a ver de la respuesta cortada no se
     * guardó: llega otra vez, entera.
     *
     * @return Generator<int, array{string, array<string, mixed>}, mixed, TurnResult>
     *
     * @throws ConversationAwaitingApproval
     * @throws ConversationBusyException
     * @throws MissingAiKey
     * @throws NothingToResume
     */
    public function resume(Conversation $conversation): Generator
    {
        [$lock, $agent] = $this->acquire($conversation);
        try {
            $run = $agent->inspect();
            if ($run === null) {
                throw new NothingToResume;
            }
            if ($run->status === WorkflowStatus::Suspended) {
                throw new ConversationAwaitingApproval;
            }
            if (! UnfinishedTurn::canContinue($run)) {
                throw new ConversationBusyException;
            }
        } catch (Throwable $exception) {
            $lock->release();
            throw $exception;
        }

        return $this->streamed($conversation, $agent, $lock, fn () => $agent->events(
            ExecutionRequest::resume(expectedRunId: $run->runId, expectedExecutionAttempt: $run->executionAttempt),
        ));
    }
    /**
     * @param  list<array{id: string, decision: 'aprobar'|'rechazar', motivo?: ?string}>  $decisions
     *
     * @throws NoPendingApproval
     * @throws ValidationException si una decisión no corresponde a nada pendiente
     */
    public function decide(Conversation $conversation, array $decisions): TurnResult
    {
        return $this->locked($conversation, function (Agent $agent) use ($conversation, $decisions) {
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

            try {
                return $agent->submitApprovalDecisions($payload)->run();
            } finally {
                $this->settle($conversation, $agent, $decisions);
            }
        });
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
    /**
     * @param  Closure(): Generator<int, object, mixed, AgentState>  $start
     * @return Generator<int, array{string, array<string, mixed>}, mixed, TurnResult>
     */
    private function streamed(Conversation $conversation, Agent $agent, Lock $lock, Closure $start): Generator
    {
        try {
            try {
                $events = $start();
                $tags = new ThinkingTags;
                foreach ($events as $event) {
                    if ($event instanceof TextChunk) {
                        foreach ($tags->feed($event->content) as [$kind, $text]) {
                            yield [$kind, ['text' => $text]];
                        }
                    } elseif ($event instanceof ReasoningChunk) {
                        yield ['thinking', ['text' => $event->content]];
                    } elseif ($event instanceof KeySwitchChunk) {
                        yield ['step', ['type' => 'key_switch']];
                    } elseif ($event instanceof ToolResultChunk && $event->tool->getName() === 'registrar_plan' && $event->tool->getApprovalState() !== ApprovalState::Rejected) {
                        // El plan que descartó el usuario no es un paso fallido del agente.
                        $result = $event->tool->getResult();
                        $failed = $result instanceof ToolOutput && $result->isError();
                        yield ['step', [
                            'type' => $failed ? 'plan_rejected' : 'tool_done',
                            'reason' => $failed ? (json_decode((string) $result, true)['error']['message'] ?? null) : null,
                        ]];
                    }
                }
                foreach ($tags->flush() as [$kind, $text]) {
                    yield [$kind, ['text' => $text]];
                }
                $state = $events->getReturn();
            } catch (Throwable $exception) {
                throw TurnStops::requested($conversation->getKey()) ? new TurnStopped : self::translated($exception);
            }

            return $this->result($conversation, $agent, $state);
        } finally {
            $lock->release();
        }
    }
    /**
     * Retoma el turno en pausa: el mensaje llega al modelo como el motivo del rechazo.
     *
     * @param  list<Action>  $pending
     */
    private function answered(Agent $agent, array $pending, string $prompt): Generator
    {
        $decisions = [];
        foreach ($pending as $action) {
            $decisions[$action->id] = ['reject', $prompt];
        }

        return $agent->submitApprovalDecisions($decisions)->events();
    }
    /**
     * Marca los planes decididos, salvo los que aún esperan decisión. Aunque el modelo falle después,
     * NeuronAI ya tomó la decisión: el plan no sigue pendiente.
     *
     * @param  list<array{id: string, decision: 'aprobar'|'rechazar', motivo?: ?string}>  $decisions
     */
    private function settle(Conversation $conversation, Agent $agent, array $decisions): void
    {
        if ($decisions === []) {
            return;
        }
        $waiting = array_map(fn (Action $action) => $action->id, $agent->pendingApprovals());
        $this->proposals->decided($conversation, array_values(array_filter(
            $decisions,
            fn (array $decision) => ! in_array($decision['id'], $waiting, true),
        )));
    }

    /** Las decisiones que el historial ya tiene: si el proceso murió antes de anotarlas, se anotan ahora. */
    private function decidedInHistory(Conversation $conversation, Agent $agent): void
    {
        $decisions = [];
        foreach ($agent->getChatHistory()->getMessages() as $message) {
            foreach ($message instanceof ToolResultMessage ? $message->getToolCalls() : [] as $call) {
                $state = $call->getApprovalState();
                if ($call->getName() === PlanProposals::TOOL && in_array($state, [ApprovalState::Approved, ApprovalState::Rejected], true)) {
                    $decisions[] = [
                        'id' => (string) $call->getCallId(),
                        'decision' => $state === ApprovalState::Approved ? 'aprobar' : 'rechazar',
                        'motivo' => $call->getRejectReason() === null ? null : Str::limit($call->getRejectReason(), 990),
                    ];
                }
            }
        }
        $this->settle($conversation, $agent, $decisions);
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
        TurnStops::clear($conversation->getKey());
        try {
            return [$lock, $this->agents->for($conversation)];
        } catch (Throwable $exception) {
            $lock->release();
            throw $exception;
        }
    }
    /**
     * Los errores de NeuronAI que el cliente entiende: otro proceso ocupa el hilo (o lo dejó en
     * pausa esperando una decisión); cualquier otro fallo del agente se reporta y llega sin detalles.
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
    /** Encola el resumen de lo que el modelo dejó de recibir. Si no se puede, el turno no falla: se vuelve a intentar en el siguiente. */
    private function summarizeOld(Conversation $conversation): void
    {
        if (! $this->summarizes) {
            return;
        }
        try {
            if (SummaryAgent::isBehind($conversation)) {
                SummarizeConversationJob::dispatch($conversation->getKey());
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** Si el turno quedó en pausa, sus planes quedan anotados y cada aprobación lleva el id del suyo. */
    private function result(Conversation $conversation, Agent $agent, AgentState $state): TurnResult
    {
        $conversation->touch();
        $pending = $state->isInterrupted() ? $agent->pendingApprovals() : [];
        $plans = $this->proposals->record($conversation, $pending);
        $this->decidedInHistory($conversation, $agent);
        $this->summarizeOld($conversation);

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
                'texto' => ($plans[$action->id] ?? null)?->text(),
            ], $pending),
            model: $agent->getProvider()->getModel(),
            fromBackup: $agent->getProvider() instanceof FallbackProvider && $agent->getProvider()->answeredByBackup(),
        );
    }
}
