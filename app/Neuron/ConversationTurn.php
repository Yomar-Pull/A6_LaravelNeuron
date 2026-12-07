<?php

namespace App\Neuron;

use App\Models\Conversation;
use App\Neuron\Agents\OrchestratorAgent;
use App\Neuron\Exceptions\ConversationError;
use App\Neuron\Exceptions\MissingAiKey;
use App\Neuron\Providers\KeyRouter;
use App\Neuron\Providers\KeySwitchChunk;
use App\Neuron\Providers\ThinkingTags;
use App\Permissions\AccountSuspension;
use App\Plans\Exceptions\PlanError;
use App\Plans\PlanProposals;
use Carbon\CarbonInterface;
use Closure;
use Generator;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use NeuronAI\Agent\Agent;
use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\Interrupt\Action;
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
    /** La columna del motivo admite 1000 caracteres; el mensaje completo queda en el historial. */
    private const REASON_LENGTH = 990;

    public function __construct(private OrchestratorAgent $agents, private PlanProposals $proposals, private int $lockSeconds) {}
    /** El lock de la conversación: quien lo tiene es el único que trabaja en ella. */
    public static function lock(Conversation $conversation, int $seconds): Lock
    {
        return Cache::lock("agente.conversacion.{$conversation->getKey()}", $seconds);
    }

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
     * @throws ConversationError
     * @throws MissingAiKey
     */
    public function stream(Conversation $conversation, string $prompt): Generator
    {
        [$lock, $agent] = $this->acquire($conversation);

        return $this->streamed($conversation, $agent, $lock, function () use ($conversation, $agent, $prompt) {
            $pending = $agent->pendingApprovals();
            if ($pending === []) {
                return yield from $agent->stream(new UserMessage($prompt));
            }
            try {
                return yield from $this->answered($agent, $pending, $prompt);
            } finally {
                $this->settle($conversation, $agent, array_map(
                    fn (Action $action) => ['id' => $action->id, 'decision' => 'rechazar', 'motivo' => Str::limit($prompt, self::REASON_LENGTH)],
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
     * @throws ConversationError
     * @throws MissingAiKey
     */
    public function resume(Conversation $conversation): Generator
    {
        [$lock, $agent] = $this->acquire($conversation);
        try {
            $run = $agent->inspect();
            if ($run === null) {
                throw ConversationError::nothingToResume();
            }
            if ($run->status === WorkflowStatus::Suspended) {
                throw ConversationError::awaitingApproval();
            }
            if (! UnfinishedTurn::canContinue($run)) {
                throw ConversationError::busy();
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
     * @throws PlanError si no hay nada pendiente o la decisión no corresponde a lo pendiente (otra petición
     *                   ya lo decidió)
     */
    public function decide(Conversation $conversation, array $decisions): TurnResult
    {
        return $this->locked($conversation, function (Agent $agent) use ($conversation, $decisions) {
            $pending = array_map(fn (Action $action) => $action->id, $agent->pendingApprovals());
            if ($pending === []) {
                throw PlanError::notPending();
            }
            $payload = [];
            foreach ($decisions as $decision) {
                if (! in_array($decision['id'], $pending, true)) {
                    throw PlanError::notPending();
                }
                // NeuronAI acepta 'reject' o ['reject', motivo], pero no un motivo null.
                $reason = $decision['motivo'] ?? null;
                $payload[$decision['id']] = match (true) {
                    $decision['decision'] === 'aprobar' => 'approve',
                    $reason === null || $reason === '' => 'reject',
                    default => ['reject', $reason],
                };
            }

            // La hora de la decisión es la de ahora: el turno que sigue espera al modelo y las etapas ya corren.
            $decidedAt = now();
            try {
                return $agent->submitApprovalDecisions($payload)->run();
            } finally {
                $this->settle($conversation, $agent, array_map(fn (array $decision) => [...$decision, 'decidido_en' => $decidedAt], $decisions));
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
                    } elseif ($event instanceof ToolResultChunk && $event->tool->getName() === PlanProposals::TOOL && $event->tool->getApprovalState() !== ApprovalState::Rejected) {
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
                throw StopSignal::requested($conversation->getKey()) ? ConversationError::stopped() : self::translated($exception);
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
     * @param  list<array{id: string, decision: 'aprobar'|'rechazar', motivo?: ?string, decidido_en?: CarbonInterface}>  $decisions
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
                        'motivo' => $call->getRejectReason() === null ? null : Str::limit($call->getRejectReason(), self::REASON_LENGTH),
                    ];
                }
            }
        }
        $this->settle($conversation, $agent, $decisions);
    }

    /**
     * Toma la conversación y arma su agente. Si el agente no se puede armar (falta la clave de IA) o su dueño
     * acaba de quedar suspendido, la conversación se libera antes de propagar el error.
     *
     * El turno puede durar tanto como su lock: el límite de PHP (max_execution_time, 30 s por defecto)
     * cortaría una respuesta larga, o una clave caída que tarda en fallar antes de pasar a la siguiente.
     *
     * @return array{Lock, Agent}
     */
    private function acquire(Conversation $conversation): array
    {
        $lock = self::lock($conversation, $this->lockSeconds);
        if (! $lock->get()) {
            throw ConversationError::busy();
        }
        set_time_limit($this->lockSeconds);
        StopSignal::clear($conversation->getKey());
        try {
            // Después de borrar el pedido de detener, no antes: si lo suspenden ahora, o se ve aquí o llega el pedido.
            AccountSuspension::ensureStillActive($conversation->user);

            return [$lock, $this->agents->forConversation($conversation)];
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
            return $exception->status === WorkflowStatus::Suspended ? ConversationError::awaitingApproval() : ConversationError::busy();
        }
        if ($exception instanceof WorkflowRefusedException) {
            return ConversationError::busy();
        }
        if ($exception instanceof NeuronException) {
            report($exception);

            return ConversationError::failed($exception);
        }

        return $exception;
    }
    /** Si el turno quedó en pausa, sus planes quedan anotados y el chat los muestra. */
    private function result(Conversation $conversation, Agent $agent, AgentState $state): TurnResult
    {
        $conversation->touch();
        $pending = $state->isInterrupted() ? $agent->pendingApprovals() : [];
        $plans = $this->proposals->record($conversation, $pending);
        $this->decidedInHistory($conversation, $agent);

        return new TurnResult(
            plans: array_values($plans),
            model: $agent->getProvider()->getModel(),
            fromBackup: $agent->getProvider() instanceof KeyRouter && $agent->getProvider()->answeredByBackup(),
        );
    }
}
