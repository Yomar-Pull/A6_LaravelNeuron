<?php

namespace App\Services\Agent;

use App\Models\Conversation;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use NeuronAI\Agent\Agent;
use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\Interrupt\Action;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Exceptions\NeuronException;
use NeuronAI\Exceptions\RunInFlightException;
use NeuronAI\Exceptions\WorkflowRefusedException;
use NeuronAI\Workflow\WorkflowStatus;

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
    public function __construct(private ConversationAgent $agents, private int $lockSeconds) {}
    public function send(Conversation $conversation, string $prompt): TurnResult
    {
        return $this->locked($conversation, fn (Agent $agent) => $agent->chat(new UserMessage($prompt)));
    }
    /**
     * @param  list<array{id: string, decision: 'aprobar'|'rechazar', motivo?: ?string}>  $decisions
     *
     * @throws NoPendingApproval
     * @throws ValidationException si una decisión no corresponde a nada pendiente
     */
    public function decide(Conversation $conversation, array $decisions): TurnResult
    {
        return $this->locked($conversation, function (Agent $agent) use ($decisions) {
            $pending = array_map(fn (Action $action) => $action->id, $agent->pendingApprovals());
            if ($pending === []) {
                throw new NoPendingApproval;
            }
            $payload = [];
            foreach ($decisions as $decision) {
                if (! in_array($decision['id'], $pending, true)) {
                    throw ValidationException::withMessages(['decisiones' => 'Esa aprobación no existe o ya se decidió.']);
                }
                $payload[$decision['id']] = $decision['decision'] === 'aprobar'
                    ? 'approve'
                    : ['reject', $decision['motivo'] ?? null];
            }

            return $agent->submitApprovalDecisions($payload)->run();
        });
    }
    /** @param  Closure(Agent): AgentState  $step */
    private function locked(Conversation $conversation, Closure $step): TurnResult
    {
        $lock = Cache::lock("agente.conversacion.{$conversation->getKey()}", $this->lockSeconds);
        if (! $lock->get()) {
            throw new ConversationBusyException;
        }
        try {
            $agent = $this->agents->for($conversation);
            try {
                $state = $step($agent);
            } catch (RunInFlightException $refused) {
                // El hilo lo ocupa un turno en pausa (espera una decisión) o uno que otro proceso ejecuta.
                throw $refused->status === WorkflowStatus::Suspended ? new ConversationAwaitingApproval : new ConversationBusyException;
            } catch (WorkflowRefusedException) {
                throw new ConversationBusyException;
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
                pendingApprovals: $state->isInterrupted() ? array_map(fn (Action $action) => [
                    'id' => $action->id,
                    'herramienta' => $action->name,
                    'motivo' => $action->reason,
                    'argumentos' => $action->inputs,
                ], $agent->pendingApprovals()) : [],
            );
        } finally {
            $lock->release();
        }
    }
}
