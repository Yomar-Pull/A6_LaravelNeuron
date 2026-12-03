<?php

namespace App\Neuron\Agents;

use App\Models\AgentMessage;
use App\Models\AgentRun;
use App\Neuron\Exceptions\StageStopped;
use App\Neuron\Middleware\AgentLimits;
use App\Neuron\Providers\AiProviders;
use NeuronAI\Agent\Agent;
use NeuronAI\Agent\Nodes\ChatNode;
use NeuronAI\Chat\History\EloquentMessageStore;
use NeuronAI\Chat\History\MessageStoreInterface;
use NeuronAI\Exceptions\ToolException;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Workflow\Persistence\EloquentPersistence;
use NeuronAI\Workflow\Persistence\PersistenceInterface;
use Throwable;

/**
 * Lo común de nuestros agentes de NeuronAI: el historial y las ejecuciones quedan en nuestras tablas, en
 * la base de la empresa; la ventana de contexto, la reserva y los límites salen de config/agent.php; y una
 * herramienta que falla no aborta la ejecución.
 *
 * El contenedor arma el agente (nunca como singleton) y `forConversation()` o `forStage()` devuelve una
 * copia para un hilo.
 */
abstract class BaseAgent extends Agent
{
    public function __construct(protected readonly AiProviders $aiProviders)
    {
        parent::__construct();
        $this->toolMaxRuns = $this->limits()['steps'];
    }

    /** @return array{steps: int, rejections: int, unauthorized: int} */
    abstract protected function limits(): array;

    protected function messageStore(): MessageStoreInterface
    {
        return new EloquentMessageStore(AgentMessage::class);
    }

    protected function persistence(): PersistenceInterface
    {
        return new EloquentPersistence(AgentRun::class);
    }

    protected function contextWindow(): int
    {
        return config('agent.model.context_window');
    }

    protected function historyTrimRatio(): float
    {
        return config('agent.model.history_trim_ratio');
    }

    protected function leaseTimeout(): ?int
    {
        return config('agent.lease_seconds');
    }

    protected function middleware(): array
    {
        return [ChatNode::class => [new AgentLimits(...$this->limits())]];
    }

    protected function resolveToolErrorHandler(): callable
    {
        return $this->toolFailure(...);
    }

    /**
     * Una herramienta que falla no aborta la ejecución: el error vuelve al modelo como resultado de la
     * llamada y sigue. Sin esto, NeuronAI deja escapar la excepción. Lo que detiene una etapa (un permiso
     * perdido, una tarea que no se pudo hacer) sí escapa: RunStageJob la falla sin reintentos.
     */
    protected function toolFailure(Throwable $exception, ToolCall $call): ?ToolOutput
    {
        if ($exception instanceof StageStopped) {
            return null;
        }
        if ($exception instanceof ToolException) {
            // Algo que el modelo puede corregir: una herramienta que no existe, demasiados intentos…
            return ToolOutput::error($exception->getMessage());
        }
        // Un fallo nuestro (un bug, la base caída): el detalle queda en el log y el modelo no lo ve.
        report($exception);

        return ToolOutput::error(trim("La herramienta {$call->getName()} falló por un error interno y no se completó. {$this->afterInternalFailure()}"));
    }

    /** Qué debe hacer el modelo cuando una herramienta falla por un error nuestro. */
    protected function afterInternalFailure(): string
    {
        return '';
    }
}
