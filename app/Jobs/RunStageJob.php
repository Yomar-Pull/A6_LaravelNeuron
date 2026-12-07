<?php

namespace App\Jobs;

use App\Enums\StageStatus;
use App\Models\ExecutionStage;
use App\Neuron\Agents\StageAgent;
use App\Neuron\Exceptions\StageStopped;
use App\Plans\PlanExecution;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\MaxAttemptsExceededException;
use NeuronAI\Exceptions\RunInFlightException;
use NeuronAI\Workflow\WorkflowRunSnapshot;
use NeuronAI\Workflow\WorkflowStatus;
use Throwable;

/**
 * Ejecuta una etapa en un worker. Varios workers ejecutan etapas distintas al mismo tiempo. stancl
 * (QueueTenancyBootstrapper) guarda en el job la empresa que lo encoló y la restaura al ejecutarlo.
 *
 * La ejecución de NeuronAI se reserva con el id de la etapa: si el worker muere o el modelo falla, el
 * reintento continúa esa misma ejecución desde su último paso guardado, en lugar de empezar otra. Su
 * resultado se conserva hasta que la etapa queda guardada como completada (acknowledge).
 *
 * Único por etapa (ShouldBeUnique): mientras su job está en la cola, esperando, corriendo o por reintentarse,
 * despacharlo otra vez no hace nada. Así `etapas:reencolar` solo repone el job que se perdió.
 */
class RunStageJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;
    /**
     * Sin límite de tiempo: una etapa puede tardar horas, y quien pidió el plan puede interrumpirla.
     * La cola la vuelve a entregar cada `retry_after`, por si su worker murió. NeuronAI pide un `retry_after`
     * mayor que el timeout; aquí no puede serlo, y la copia que llega mientras la etapa corre solo espera (isLive).
     */
    public int $timeout = 0;
    /** Sin límite de entregas: si la etapa sigue corriendo, la entrega repetida solo espera. */
    public int $tries = 0;
    /**
     * Los intentos de la etapa que pueden fallar; el frontend los muestra. Los cuenta la etapa (`intentos`),
     * no la cola: también cuenta el intento cuyo worker murió sin lanzar un error.
     */
    public const MAX_EXCEPTIONS = 3;
    /** Una etapa que una y otra vez tumba a su worker no lanza excepciones: se deja de retomar. */
    private const MAX_ATTEMPTS = 10;
    /** @var list<int> */
    public array $backoff = [10, 60];
    /**
     * Cuánto dura el bloqueo de único si nadie lo suelta. Lo suelta el job al terminar o fallar; si el job se
     * perdió con el bloqueo puesto, `etapas:reencolar` lo repone pasado este tiempo. Un job que espera turno
     * más que esto puede recibir una copia, que al correr no encuentra nada que hacer.
     */
    public int $uniqueFor = 3600;
    public function __construct(public string $stageId) {}
    public function uniqueId(): string
    {
        return $this->stageId;
    }
    /** En el dashboard de Horizon: filtrar por tenant o por etapa. @return list<string> */
    public function tags(): array
    {
        return ['tenant:'.tenant('id'), "etapa:{$this->stageId}"];
    }
    /** Qué hace esta entrega, según cómo están la etapa y su ejecución de NeuronAI. */
    public function handle(StageAgent $agents, PlanExecution $execution): void
    {
        $stage = ExecutionStage::query()->find($this->stageId);
        $run = $agents->for($this->stageId)->inspect();
        try {
            match (true) {
                // Borraron su conversación, y con ella lo que NeuronAI guardó.
                $stage === null => null,
                // Una entrega repetida de una etapa que ya terminó: suelta lo que pudo quedar guardado.
                $stage->estado->isFinished() => $agents->for($this->stageId)->free(),
                // Otro worker la está ejecutando: se vuelve a mirar cuando venza su reserva.
                StageAgent::isLive($run) => $this->release($run->leaseExpiresAt - time()),
                // El agente ya respondió, pero su worker murió antes de guardarlo o lo está guardando ahora.
                $run?->status === WorkflowStatus::Completed => $this->saveAnswered($agents->forStage($stage), $stage, $execution, $run),
                $stage->intentos >= self::MAX_ATTEMPTS => $this->fail(new MaxAttemptsExceededException('La etapa agotó sus intentos.')),
                default => $this->attempt($agents->forStage($stage), $stage, $execution),
            };
        } catch (StageStopped $stopped) {
            // Sin la clave de quien pidió el plan, si ya no está activo o si el agente no pudo hacerla:
            // reintentar daría lo mismo. Las etapas que dependen de esta no empiezan.
            $this->fail($stopped);
        }
    }
    /** Agotados los intentos: la etapa falla y las que esperaban por ella se cancelan. */
    public function failed(?Throwable $exception = null): void
    {
        $stage = ExecutionStage::query()->find($this->stageId);
        if ($stage === null) {
            return;
        }
        // Solo estos motivos son para el usuario; el de otro error puede traer datos internos.
        app(PlanExecution::class)->fail($stage, $exception instanceof StageStopped ? $exception->getMessage() : 'El agente no pudo completar la etapa.');
        app(StageAgent::class)->for($this->stageId)->free();
    }
    /** Un intento nuevo. Pudo cancelarse o terminar desde que se leyó: entonces no se llama al modelo. */
    private function attempt(StageAgent $agent, ExecutionStage $stage, PlanExecution $execution): void
    {
        if ($execution->begin($stage)) {
            $this->perform($agent, $stage, $execution);
        }
    }
    /** Toma la respuesta que el agente ya dio, sin volver a llamar al modelo. Si su worker la está guardando ahora, no es otro intento. */
    private function saveAnswered(StageAgent $agent, ExecutionStage $stage, PlanExecution $execution, WorkflowRunSnapshot $answered): void
    {
        if ($stage->estado === StageStatus::Running || $execution->begin($stage)) {
            $this->perform($agent, $stage, $execution, $answered);
        }
    }
    /** El agente trabaja en la etapa y su respuesta se guarda; después NeuronAI la suelta. */
    private function perform(StageAgent $agent, ExecutionStage $stage, PlanExecution $execution, ?WorkflowRunSnapshot $answered = null): void
    {
        try {
            $execution->complete($stage, $agent->work($answered));
            $agent->acknowledge($stage->getKey());
        } catch (RunInFlightException $running) {
            // Otro worker la tomó en este instante: este intento no llegó a empezar.
            $execution->undoAttempt($stage);
            $this->release(max(1, ($running->leaseExpiresAt ?? time() + 60) - time()));
        } catch (Throwable $exception) {
            $this->failedAttempt($exception, $agent, $stage, $execution);
        }
    }
    /** Un intento que no terminó: se reintenta, o falla la etapa si era su último intento. */
    private function failedAttempt(Throwable $exception, StageAgent $agent, ExecutionStage $stage, PlanExecution $execution): void
    {
        // Interrumpieron el plan (la llamada o el comando se cortó a propósito), borraron su conversación u
        // otra entrega ya la guardó: no es un fallo, y la etapa no se va a retomar.
        if ($stage->fresh()?->estado->isFinished() ?? true) {
            $agent->free();

            return;
        }
        if ($exception instanceof StageStopped || ! $this->queued()) {
            throw $exception;
        }
        // En el último intento falla ya: la cola, que solo cuenta excepciones, la volvería a encolar y quedaría
        // en curso sin worker.
        $execution->retrying($stage, $this->backoff[$this->attempts() - 1] ?? end($this->backoff), self::MAX_EXCEPTIONS)
            ? throw $exception
            : $this->fail($exception);
    }
    /** Si hay una cola que reintente: la síncrona no reintenta, y sin cola (una llamada directa) tampoco. */
    private function queued(): bool
    {
        return $this->job !== null && $this->job->getConnectionName() !== 'sync';
    }
}
