<?php

namespace App\Neuron\Middleware;

use App\Neuron\Exceptions\AgentLimitReached;

use NeuronAI\Agent\AgentResources;
use NeuronAI\Agent\AgentState;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Tools\ApprovalState;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Workflow\Events\Event;
use NeuronAI\Workflow\Middleware\WorkflowMiddleware;
use NeuronAI\Workflow\NodeInterface;
use NeuronAI\Workflow\WorkflowResources;
use NeuronAI\Workflow\WorkflowState;

/**
 * Los límites de un turno o de una etapa. Una petición rechazada vuelve al modelo para que la corrija,
 * pero no para siempre; si pidió algo que no está permitido, se corta antes.
 *
 * Se revisa antes de cada llamada al modelo y se cuenta en el historial guardado: reintentar una etapa
 * o retomar un turno no reinicia la cuenta. Un mensaje nuevo del usuario sí. Que el usuario rechace un
 * plan no cuenta: no es un error del agente.
 */
final readonly class AgentLimits implements WorkflowMiddleware
{
    /** Lo que el usuario no tiene asignado o no está permitido, por su código o porque no está en la lista. */
    private const UNAUTHORIZED = '/"(AGENTE|DESTINO|REPOSITORIO|COMANDO|ARGUMENTO)_NO_AUTORIZADO"|"INSTRUCCION_NO_AUTORIZADA"|"PLAN_NO_AUTORIZADO"|"APROBACION_NO_AUTORIZADA"|"SOLO_LECTURA"|"ARCHIVO_PROTEGIDO"|"code":"RUTA_NO_AUTORIZADA"|^Parameter "[^"]+" must be one of /';

    public function __construct(private int $steps, private int $rejections, private int $unauthorized) {}

    /** @throws AgentLimitReached */
    public function before(NodeInterface $node, Event $event, WorkflowState $state, WorkflowResources $resources): void
    {
        if (! $state instanceof AgentState || ! $resources instanceof AgentResources) {
            return;
        }
        // La pregunta de un turno nuevo todavía no está en el historial: lo que hay es de antes.
        foreach ($state->request->messages as $message) {
            if (self::isQuestion($message)) {
                return;
            }
        }
        $calls = self::callsOfTheTurn($resources->history->getMessages());
        $rejected = array_filter($calls, self::wasRejected(...));
        $unauthorized = array_filter($rejected, fn (ToolCall $call) => preg_match(self::UNAUTHORIZED, (string) $call->getResult()) === 1);

        if (count($unauthorized) >= $this->unauthorized) {
            throw AgentLimitReached::unauthorized($this->unauthorized);
        }
        if (count($rejected) >= $this->rejections) {
            throw AgentLimitReached::rejections($this->rejections);
        }
        if (count($calls) >= $this->steps) {
            throw AgentLimitReached::steps($this->steps);
        }
    }

    public function after(NodeInterface $node, Event $result, WorkflowState $state, WorkflowResources $resources): void {}

    /**
     * @param  array<int, Message>  $messages
     * @return list<ToolCall>
     */
    private static function callsOfTheTurn(array $messages): array
    {
        $calls = [];
        foreach ($messages as $message) {
            if (self::isQuestion($message)) {
                $calls = [];
            } elseif ($message instanceof ToolResultMessage) {
                // Descartar un plan es un mensaje del usuario: la cuenta empieza otra vez.
                if (array_any($message->getToolCalls(), fn (ToolCall $call) => $call->getApprovalState() === ApprovalState::Rejected)) {
                    $calls = [];

                    continue;
                }
                array_push($calls, ...array_values($message->getToolCalls()));
            }
        }

        return $calls;
    }

    private static function isQuestion(Message $message): bool
    {
        return $message instanceof UserMessage && ! $message instanceof ToolResultMessage;
    }

    private static function wasRejected(ToolCall $call): bool
    {
        if (! $call->hasResult() || $call->getApprovalState() === ApprovalState::Rejected) {
            return false;
        }
        $result = $call->getResult();

        return $result instanceof ToolOutput && $result->isError();
    }
}
