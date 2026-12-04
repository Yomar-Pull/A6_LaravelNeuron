<?php

namespace App\Neuron\Agents;

use App\Models\Conversation;
use App\Neuron\Exceptions\MissingAiKey;
use App\Neuron\Middleware\SummarizationWithoutReasoning;
use App\Neuron\Providers\AiProviders;
use App\Neuron\RunContext;
use App\Neuron\StopSignal;
use App\Neuron\Tools\ExecutionPlanTool;
use App\Neuron\Tools\ReadMemoryTool;
use App\Neuron\Tools\SaveMemoryTool;
use App\Neuron\Tools\SearchMemoryTool;
use App\Permissions\UserCatalog;
use App\Plans\PlanExecution;
use App\Plans\PlanRegistry;
use App\Plans\PlanValidator;
use NeuronAI\Agent\Nodes\InferenceNode;
use NeuronAI\Providers\AIProviderInterface;

/**
 * El orquestador: conversa con el usuario, propone planes (`registrar_plan`) y usa la memoria del usuario. El hilo
 * es la conversación. Sus herramientas reciben el usuario de la conversación, no el que diga el modelo.
 *
 * Una conversación larga se resume con Summarization de NeuronAI, con sus valores por defecto: cuando el
 * historial pasa de 50 000 tokens, antes de responder, los mensajes viejos se reemplazan por un resumen
 * y quedan los 5 últimos, sin el pensamiento del modelo (ver SummarizationWithoutReasoning). Los mensajes
 * resumidos se borran.
 */
final class OrchestratorAgent extends BaseAgent
{
    private Conversation $conversation;

    public function __construct(
        AiProviders $aiProviders,
        private readonly UserCatalog $catalog,
        private readonly PlanValidator $validator,
        private readonly PlanRegistry $registry,
        private readonly PlanExecution $execution,
    ) {
        parent::__construct($aiProviders);
    }

    /**
     * El agente de esa conversación. Sus claves de IA se buscan ya: sin ninguna, el turno no empieza.
     *
     * @throws MissingAiKey
     */
    public function forConversation(Conversation $conversation): static
    {
        $agent = $this->for($conversation->getKey());
        $agent->conversation = $conversation;

        return $agent->setAiProvider($agent->provider());
    }

    protected function provider(): AIProviderInterface
    {
        $conversationId = $this->conversation->getKey();

        return $this->aiProviders->for($this->conversation->user_id, fn (): bool => StopSignal::requested($conversationId));
    }

    protected function instructions(): string
    {
        return (string) file_get_contents(resource_path('orquestador/instrucciones-planificacion.md'));
    }

    protected function tools(): array
    {
        $context = RunContext::for($this->conversation);

        return [
            ExecutionPlanTool::make($context, $this->catalog, $this->validator, $this->registry, $this->execution),
            SaveMemoryTool::make($context, $this->catalog),
            SearchMemoryTool::make($context, $this->catalog),
            ReadMemoryTool::make($context, $this->catalog),
        ];
    }

    /**
     * El resumen va en InferenceNode, como recomienda NeuronAI: cubre chat, stream y structured. Corre
     * después de AgentLimits (ChatNode), que viene primero en la lista.
     */
    protected function middleware(): array
    {
        $middleware = parent::middleware();
        $middleware[InferenceNode::class] = [new SummarizationWithoutReasoning(
            summaryPrompt: (string) file_get_contents(resource_path('orquestador/instrucciones-resumen.md')),
        )];

        return $middleware;
    }

    protected function limits(): array
    {
        return config('agent.limits.chat');
    }

    protected function afterInternalFailure(): string
    {
        return 'Avísale al usuario.';
    }
}
