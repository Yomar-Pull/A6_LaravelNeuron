<?php

namespace App\Neuron\Agents;

use App\Neuron\Middleware\AgentLimits;
use App\Neuron\Providers\AiProviders;
use App\Neuron\TurnStops;
use App\Neuron\RunContext;

use App\Models\AgentMessage;
use App\Models\AgentRun;
use App\Models\Conversation;
use App\Neuron\Tools\ExecutionPlanTool;
use App\Neuron\Tools\MemoryTool;
use NeuronAI\Agent\Agent;
use NeuronAI\Agent\Nodes\ChatNode;
use NeuronAI\Chat\History\EloquentMessageStore;
use NeuronAI\Exceptions\ToolException;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Workflow\Persistence\EloquentPersistence;
use Throwable;

/**
 * Arma el agente de NeuronAI de una conversación. Es el único lugar que conoce cómo se configura
 * NeuronAI: el hilo es la conversación, y el historial y las ejecuciones quedan en nuestras tablas,
 * en la base de la empresa. Sus herramientas reciben el
 * usuario de la conversación, no el que diga el modelo.
 */
final readonly class ConversationAgent
{
    public function __construct(
        private AiProviders $providers,
        private string $instructions,
        private int $contextWindow,
        private float $historyTrimRatio,
        private int $leaseSeconds,
        /** @var array{steps: int, rejections: int, unauthorized: int} */
        private array $limits,
        private ExecutionPlanTool $planTool,
        /** @var list<MemoryTool> guardar_memoria, buscar_memoria y leer_memoria */
        private array $memoryTools,
    ) {}
    public function for(Conversation $conversation): Agent
    {
        $context = RunContext::for($conversation);

        return Agent::make()
            ->setThreadId($conversation->getKey())
            ->setAiProvider($this->providers->for($conversation->user_id, fn () => TurnStops::requested($conversation->getKey())))
            ->setInstructions($this->instructions)
            ->setMessageStore(new EloquentMessageStore(AgentMessage::class))
            ->setPersistence(new EloquentPersistence(AgentRun::class))
            ->setContextWindow($this->contextWindow)
            ->setHistoryTrimRatio($this->historyTrimRatio)
            ->setLeaseTimeout($this->leaseSeconds)
            ->addTool([
                $this->planTool->for($context),
                ...array_map(fn (MemoryTool $tool) => $tool->for($context), $this->memoryTools),
            ])
            ->toolMaxRuns($this->limits['steps'])
            ->addMiddleware(ChatNode::class, new AgentLimits(...$this->limits))
            ->toolErrorHandler(self::toolFailure(...));
    }
    /**
     * Una herramienta que falla no aborta el turno: el error vuelve al modelo como resultado de la
     * llamada y el turno sigue. Sin esto, NeuronAI deja escapar la excepción y el usuario recibe 502.
     */
    private static function toolFailure(Throwable $exception, ToolCall $call): ToolOutput
    {
        if ($exception instanceof ToolException) {
            // Algo que el modelo puede corregir: una herramienta que no existe, demasiados intentos…
            return ToolOutput::error($exception->getMessage());
        }
        // Un fallo nuestro (un bug, la base caída): el detalle queda en el log y el modelo no lo ve.
        report($exception);

        return ToolOutput::error("La herramienta {$call->getName()} falló por un error interno y no se completó. Avísale al usuario.");
    }
}
