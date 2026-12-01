<?php

namespace App\Jobs;

use App\Models\ExecutionStage;
use App\Models\Tenant;
use App\Services\Agent\InactiveRequester;
use App\Services\Agent\MissingAiKey;
use App\Services\Agent\StageAgent;
use App\Services\Plans\PlanExecution;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use NeuronAI\Agent\Events\AgentStartEvent;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Exceptions\RunInFlightException;
use NeuronAI\Workflow\Executor\ExecutionRequest;
use NeuronAI\Workflow\WorkflowStatus;

/**
 * Ejecuta una etapa en un worker. Varios workers ejecutan etapas distintas al mismo tiempo.
 *
 * La ejecución de NeuronAI se reserva con el id de la etapa: si el worker muere o el modelo falla, el
 * reintento continúa esa misma ejecución desde su último paso guardado, en lugar de empezar otra. Su
 * resultado se conserva hasta que la etapa queda guardada como completada (acknowledge).
 */
class RunStageJob implements ShouldQueue
{
    use Queueable;
    /** Los `release()` mientras otro worker tiene la etapa también cuentan como intentos. */
    public int $tries = 10;
    public int $maxExceptions = 3;
    /**
     * Igual al lease de NeuronAI (`agent.lease_seconds`): si el job se corta, el reintento retoma la
     * etapa cuando el lease vence. `retry_after` de la cola tiene que ser mayor.
     */
    public int $timeout;
    /** @var list<int> */
    public array $backoff = [10, 60];
    public function __construct(public string $stageId, public string $tenantId)
    {
        $this->timeout = (int) config('agent.lease_seconds');
    }
    /** En el dashboard de Horizon: filtrar por tenant o por etapa. @return list<string> */
    public function tags(): array
    {
        return ["tenant:{$this->tenantId}", "etapa:{$this->stageId}"];
    }
    public function handle(TenantContext $context, StageAgent $agents, PlanExecution $execution): void
    {
        $context->set(Tenant::query()->findOrFail($this->tenantId));
        $stage = ExecutionStage::query()->findOrFail($this->stageId);
        // Una entrega repetida de una etapa que ya terminó no hace nada.
        if ($stage->estado->isFinished()) {
            return;
        }
        try {
            $agent = $agents->for($stage);
        } catch (MissingAiKey|InactiveRequester $refused) {
            // Sin la clave de quien pidió el plan, o si ya no está activo, no se llama al modelo en su
            // nombre: falla ya, sin reintentos.
            $this->fail($refused);

            return;
        }
        $execution->begin($stage);
        try {
            $state = $agent->run(ExecutionRequest::start(
                new AgentStartEvent([new UserMessage($stage->prompt)]),
                runId: $stage->getKey(),
                recoverFailed: true,
            ));
        } catch (RunInFlightException $running) {
            if ($running->status !== WorkflowStatus::Completed) {
                // Otro worker la ejecuta, o murió y su lease todavía no vence: se vuelve a intentar al vencer.
                $this->release(max(1, ($running->leaseExpiresAt ?? time() + 60) - time()));

                return;
            }
            // El agente terminó, pero el worker murió antes de guardarlo: se toma ese resultado sin volver a llamar al modelo.
            $state = $agent->run(ExecutionRequest::resume(expectedRunId: $running->runId));
        }
        $execution->complete($stage, (string) $state->getMessage()?->getContent());
        $agent->acknowledge($stage->getKey());
    }
    /** Agotados los intentos: la etapa falla y las que esperaban por ella se cancelan. */
    public function failed(): void
    {
        app(TenantContext::class)->set(Tenant::query()->findOrFail($this->tenantId));
        $stage = ExecutionStage::query()->find($this->stageId);
        if ($stage !== null) {
            app(PlanExecution::class)->fail($stage);
        }
    }
}
