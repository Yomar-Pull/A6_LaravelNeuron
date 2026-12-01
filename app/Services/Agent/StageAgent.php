<?php

namespace App\Services\Agent;

use App\Enums\TenantStatus;
use App\Enums\UserStatus;
use App\Models\Agent as CatalogAgent;
use App\Models\AgentMessage;
use App\Models\AgentRun;
use App\Models\Conversation;
use App\Models\ExecutionPlan;
use App\Models\ExecutionStage;
use App\Models\User;
use NeuronAI\Agent\Agent;
use NeuronAI\Chat\History\EloquentMessageStore;
use NeuronAI\Workflow\Persistence\EloquentPersistence;

/**
 * Arma el agente de NeuronAI que ejecuta una etapa: un hilo propio por etapa (su id), así varias
 * etapas corren a la vez sin compartir historial. Lo que produjeron sus dependencias le llega en las
 * instrucciones. Llama al modelo con la clave de quien pidió el plan.
 */
final readonly class StageAgent
{
    public function __construct(
        private AiProviders $providers,
        private string $instructions,
        private int $contextWindow,
        private float $historyTrimRatio,
        private int $leaseSeconds,
    ) {}
    public function for(ExecutionStage $stage): Agent
    {
        return Agent::make()
            ->setThreadId($stage->getKey())
            ->setAiProvider($this->providers->for($this->userOf($stage)))
            ->setInstructions($this->instructionsFor($stage))
            ->setMessageStore(new EloquentMessageStore(AgentMessage::class))
            ->setPersistence(new EloquentPersistence(AgentRun::class))
            ->setContextWindow($this->contextWindow)
            ->setHistoryTrimRatio($this->historyTrimRatio)
            ->setLeaseTimeout($this->leaseSeconds)
            ->retainCompletionUntilAcknowledged();
    }
    /**
     * Quien pidió el plan: la etapa llama al modelo con su clave. Se comprueba en cada etapa, como al
     * aprobar el plan (ExecutionPlanTool): un usuario o tenant suspendido no sigue gastando su clave.
     *
     * @throws InactiveRequester
     */
    private function userOf(ExecutionStage $stage): int
    {
        $userId = Conversation::query()
            ->whereIn('id', ExecutionPlan::query()->whereKey($stage->plan_id)->select('conversacion_id'))
            ->value('user_id');
        $active = $userId !== null && User::query()
            ->whereKey($userId)
            ->where('tenant_id', $stage->tenant_id)
            ->where('estado', UserStatus::Active)
            ->whereHas('tenant', fn ($tenant) => $tenant->where('estado', TenantStatus::Active))
            ->exists();
        if (! $active) {
            throw new InactiveRequester;
        }

        return $userId;
    }
    private function instructionsFor(ExecutionStage $stage): string
    {
        $previous = ExecutionStage::query()
            ->where('plan_id', $stage->plan_id)
            ->whereIn('etapa_id', $stage->depende_de)
            ->orderBy('etapa_id')
            ->get(['etapa_id', 'respuesta'])
            ->map(fn (ExecutionStage $done) => "### {$done->etapa_id}\n\n{$done->respuesta}")
            ->implode("\n\n");

        return strtr($this->instructions, [
            '{agente}' => $stage->agente,
            '{descripcion}' => CatalogAgent::query()->where('slug', $stage->agente)->value('descripcion') ?? 'sin descripción',
            '{repositorio}' => $stage->repositorio,
            '{rutas}' => implode(', ', $stage->rutas),
            '{previas}' => $previous === '' ? 'Esta etapa no depende de otras.' : $previous,
        ]);
    }
}
