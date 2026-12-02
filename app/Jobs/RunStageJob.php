<?php

namespace App\Jobs;

use App\Models\ExecutionStage;
use App\Services\Agent\AgentLimitReached;
use App\Services\Agent\InactiveRequester;
use App\Services\Agent\MissingAiKey;
use App\Services\Agent\StageAgent;
use App\Services\Agent\StageNotCompleted;
use App\Services\Agent\StagePermissionRevoked;
use App\Services\Plans\PlanExecution;
use App\Services\Plans\StageActivity;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use NeuronAI\Agent\Events\AgentStartEvent;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Exceptions\RunInFlightException;
use NeuronAI\Workflow\Executor\ExecutionRequest;
use NeuronAI\Workflow\WorkflowStatus;
use Throwable;

/**
 * Ejecuta una etapa en un worker. Varios workers ejecutan etapas distintas al mismo tiempo. stancl
 * (QueueTenancyBootstrapper) guarda en el job la empresa que lo encoló y la restaura al ejecutarlo.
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
    public function __construct(public string $stageId)
    {
        $this->timeout = (int) config('agent.lease_seconds');
    }
    /** En el dashboard de Horizon: filtrar por tenant o por etapa. @return list<string> */
    public function tags(): array
    {
        return ['tenant:'.tenant('id'), "etapa:{$this->stageId}"];
    }
    public function handle(StageAgent $agents, PlanExecution $execution, StageActivity $activity): void
    {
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
            // En streaming: lo que el agente piensa, escribe y ejecuta queda guardado mientras ocurre.
            $start = new AgentStartEvent([new UserMessage($stage->prompt)]);
            $start->options->stream = true;
            $state = $activity->follow($stage, $agent->events(ExecutionRequest::start(
                $start,
                runId: $stage->getKey(),
                recoverFailed: true,
            )));
        } catch (RunInFlightException $running) {
            if ($running->status !== WorkflowStatus::Completed) {
                // Otro worker la ejecuta, o murió y su lease todavía no vence: se vuelve a intentar al vencer.
                $execution->undoAttempt($stage);
                $this->release(max(1, ($running->leaseExpiresAt ?? time() + 60) - time()));

                return;
            }
            // El agente terminó, pero el worker murió antes de guardarlo: se toma ese resultado sin volver a llamar al modelo.
            $state = $agent->run(ExecutionRequest::resume(expectedRunId: $running->runId));
        } catch (AgentLimitReached $limit) {
            // Reintentar daría lo mismo: la cuenta sigue en el historial de la etapa.
            $this->fail($limit);

            return;
        } catch (StageNotCompleted $notCompleted) {
            // Reintentar daría lo mismo. Las etapas que dependen de esta no empiezan.
            $this->fail($notCompleted);

            return;
        } catch (StagePermissionRevoked $revoked) {
            // Quien pidió el plan perdió un permiso a mitad de la etapa: falla ya, sin reintentos y sin
            // haber ejecutado el comando que el modelo pidió.
            $this->fail($revoked);

            return;
        } catch (Throwable $exception) {
            if ($this->willRetry($stage)) {
                $execution->retrying($stage, $this->backoff[$this->attempts() - 1] ?? end($this->backoff), $this->maxExceptions);
            }

            throw $exception;
        }
        $execution->complete($stage, (string) $state->getMessage()?->getContent());
        $agent->acknowledge($stage->getKey());
    }
    /** La cola síncrona no reintenta, y sin cola (una llamada directa) tampoco hay quien lo haga. */
    private function willRetry(ExecutionStage $stage): bool
    {
        return $this->job !== null
            && $this->job->getConnectionName() !== 'sync'
            && $stage->intentos < $this->maxExceptions
            && $this->attempts() < $this->tries;
    }
    /** Agotados los intentos: la etapa falla y las que esperaban por ella se cancelan. */
    public function failed(?Throwable $exception = null): void
    {
        $stage = ExecutionStage::query()->find($this->stageId);
        if ($stage !== null) {
            // Solo estos motivos son para el usuario; el de otro error puede traer datos internos.
            $readable = $exception instanceof MissingAiKey || $exception instanceof InactiveRequester || $exception instanceof StagePermissionRevoked || $exception instanceof AgentLimitReached || $exception instanceof StageNotCompleted;
            app(PlanExecution::class)->fail($stage, $readable ? $exception->getMessage() : 'El agente no pudo completar la etapa.');
        }
    }
}
