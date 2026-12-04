<?php

namespace App\Jobs;

use App\Enums\StageStatus;
use App\Models\ExecutionStage;
use App\Neuron\Agents\StageAgent;
use App\Neuron\Exceptions\StageStopped;
use App\Neuron\StageActivity;
use App\Plans\PlanExecution;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\MaxAttemptsExceededException;
use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\Events\AgentStartEvent;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Exceptions\RunInFlightException;
use NeuronAI\Exceptions\WorkflowRefusedException;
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
    /**
     * Sin límite de tiempo: una etapa puede tardar horas, y quien pidió el plan puede interrumpirla.
     * La cola la vuelve a entregar cada `retry_after`, por si su worker murió.
     */
    public int $timeout = 0;
    /** Sin límite de entregas: si la etapa sigue corriendo, la entrega repetida solo espera. */
    public int $tries = 0;
    /** Los fallos con excepción que se reintentan; el frontend los muestra como intentos de la etapa. */
    public const MAX_EXCEPTIONS = 3;
    public int $maxExceptions = self::MAX_EXCEPTIONS;
    /** Una etapa que una y otra vez tumba a su worker no lanza excepciones: se deja de retomar. */
    private const MAX_ATTEMPTS = 10;
    /** @var list<int> */
    public array $backoff = [10, 60];
    public function __construct(public string $stageId) {}
    /** En el dashboard de Horizon: filtrar por tenant o por etapa. @return list<string> */
    public function tags(): array
    {
        return ['tenant:'.tenant('id'), "etapa:{$this->stageId}"];
    }
    public function handle(StageAgent $agents, PlanExecution $execution, StageActivity $activity): void
    {
        $stage = ExecutionStage::query()->find($this->stageId);
        // Borraron su conversación, o es una entrega repetida de una etapa que ya terminó: no hace nada.
        if ($stage === null || $stage->estado->isFinished()) {
            return;
        }
        // Una entrega repetida de una etapa que sigue corriendo: se vuelve a mirar cuando venza su reserva.
        $run = $agents->for($stage->getKey())->inspect();
        if ($run?->status === WorkflowStatus::Running && $run->leaseExpiresAt > time()) {
            $this->release($run->leaseExpiresAt - time());

            return;
        }
        try {
            $agent = $agents->forStage($stage);
        } catch (StageStopped $refused) {
            // Sin la clave de quien pidió el plan, o si ya no está activo, no se llama al modelo en su
            // nombre: falla ya, sin reintentos.
            $this->fail($refused);

            return;
        }
        if ($run?->status === WorkflowStatus::Completed) {
            // El agente terminó, pero su worker murió antes de guardarlo o lo está guardando ahora mismo: se
            // toma ese resultado sin volver a llamar al modelo.
            if ($stage->estado === StageStatus::Running || $execution->begin($stage)) {
                $this->save($agent, $stage, $execution, fn () => $agent->run(ExecutionRequest::resume(expectedRunId: $run->runId)));
            }

            return;
        }
        if ($stage->intentos >= self::MAX_ATTEMPTS) {
            $this->fail(new MaxAttemptsExceededException('La etapa agotó sus intentos.'));

            return;
        }
        // Pudo cancelarse o terminar desde que se leyó: no se llama al modelo.
        if (! $execution->begin($stage)) {
            return;
        }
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
            // Otro worker la tomó en este instante.
            $execution->undoAttempt($stage);
            $this->release(max(1, ($running->leaseExpiresAt ?? time() + 60) - time()));

            return;
        } catch (Throwable $exception) {
            // Interrumpieron el plan y la llamada al modelo o el comando se cortó a propósito: no es un
            // fallo ni se reintenta. La etapa no se va a retomar, así que NeuronAI suelta lo que guardó para eso.
            // Tampoco si borraron su conversación.
            $now = $stage->fresh()?->estado;
            if ($now === null || $now === StageStatus::Cancelled) {
                $agent->abandon($stage->getKey());

                return;
            }
            if ($exception instanceof StageStopped) {
                // Reintentar daría lo mismo. Las etapas que dependen de esta no empiezan.
                $this->fail($exception);

                return;
            }
            if ($this->willRetry($stage)) {
                $execution->retrying($stage, $this->backoff[$this->attempts() - 1] ?? end($this->backoff), $this->maxExceptions);
            }

            throw $exception;
        }
        $this->save($agent, $stage, $execution, fn () => $state);
    }
    /**
     * Guarda el resultado y deja que NeuronAI lo suelte. Dos entregas pueden hacerlo a la vez: se guarda una
     * sola vez, y la que llega segunda no encuentra nada que soltar.
     *
     * @param  Closure(): AgentState  $result
     */
    private function save(StageAgent $agent, ExecutionStage $stage, PlanExecution $execution, Closure $result): void
    {
        try {
            $execution->complete($stage, (string) $result()->getMessage()?->getContent());
            $agent->acknowledge($stage->getKey());
        } catch (WorkflowRefusedException $refused) {
            if ($stage->fresh()?->estado->isFinished() === false) {
                throw $refused;
            }
        }
    }
    /** La cola síncrona no reintenta, y sin cola (una llamada directa) tampoco hay quien lo haga. */
    private function willRetry(ExecutionStage $stage): bool
    {
        return $this->job !== null
            && $this->job->getConnectionName() !== 'sync'
            && $stage->intentos < $this->maxExceptions;
    }
    /** Agotados los intentos: la etapa falla y las que esperaban por ella se cancelan. */
    public function failed(?Throwable $exception = null): void
    {
        $stage = ExecutionStage::query()->find($this->stageId);
        if ($stage !== null) {
            // Solo estos motivos son para el usuario; el de otro error puede traer datos internos.
            app(PlanExecution::class)->fail($stage, $exception instanceof StageStopped ? $exception->getMessage() : 'El agente no pudo completar la etapa.');
        }
    }
}
