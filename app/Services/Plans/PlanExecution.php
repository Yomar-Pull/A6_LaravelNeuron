<?php

namespace App\Services\Plans;

use App\Enums\PlanStatus;
use App\Enums\StageStatus;
use App\Jobs\RunStageJob;
use App\Models\ExecutionPlan;
use App\Models\ExecutionStage;
use Illuminate\Support\Facades\DB;

/**
 * Lleva un plan aprobado de principio a fin: crea sus etapas, encola las que no esperan a nadie y,
 * cada vez que una termina, encola las que ya tienen todas sus dependencias completas. Las etapas
 * encoladas a la vez corren a la vez, cada una en su worker. No conoce NeuronAI.
 *
 * Todo es repetible sin efectos dobles: crear las etapas de nuevo no las duplica, y una etapa pasa a
 * `encolada` con un UPDATE condicionado, así que se encola una sola vez aunque dos dependencias
 * terminen al mismo tiempo.
 */
final class PlanExecution
{
    public function __construct(private readonly StageActivity $activity) {}
    public function start(ExecutionPlan $plan): void
    {
        DB::transaction(function () use ($plan) {
            foreach ($plan->plan['stages'] as $stage) {
                ExecutionStage::query()->firstOrCreate(
                    ['plan_id' => $plan->id, 'etapa_id' => $stage['id']],
                    [
                        'agente' => $stage['agent'],
                        'repositorio' => $stage['repository'],
                        'prompt' => $stage['prompt'],
                        'acceso' => $stage['access'] ?? 'escribir',
                        'rutas' => $stage['paths'],
                        'depende_de' => $stage['dependsOn'],
                    ],
                );
            }
            ExecutionPlan::query()->whereKey($plan->id)->where('estado', PlanStatus::Registered)->update(['estado' => PlanStatus::Running]);
            $this->enqueueReady($plan);
        });
    }
    /** Empieza un intento de la etapa. */
    public function begin(ExecutionStage $stage): void
    {
        $started = ExecutionStage::query()->whereKey($stage->id)->whereIn('estado', [StageStatus::Queued, StageStatus::Retrying])
            ->update(['estado' => StageStatus::Running, 'proximo_reintento_en' => null, 'iniciada_en' => $stage->iniciada_en ?? now()]);
        ExecutionStage::query()->whereKey($stage->id)->increment('intentos');
        $stage->refresh();
        if ($started === 1) {
            $this->activity->record($stage, 'phase', ['phase' => 'working']);
        }
    }
    /** Otro worker ya tenía la etapa: este intento no llegó a empezar. */
    public function undoAttempt(ExecutionStage $stage): void
    {
        ExecutionStage::query()->whereKey($stage->id)->where('intentos', '>', 0)->decrement('intentos');
    }
    /** El intento falló y la cola lo repetirá en `$seconds` segundos. */
    public function retrying(ExecutionStage $stage, int $seconds, int $maxAttempts): void
    {
        ExecutionStage::query()->whereKey($stage->id)->where('estado', StageStatus::Running)
            ->update(['estado' => StageStatus::Retrying, 'proximo_reintento_en' => now()->addSeconds($seconds)]);
        $this->activity->record($stage, 'retry', ['next' => $stage->intentos + 1, 'of' => $maxAttempts, 'seconds' => $seconds]);
    }
    public function complete(ExecutionStage $stage, string $answer): void
    {
        DB::transaction(function () use ($stage, $answer) {
            // La primera escritura bloquea el plan: dos etapas que terminan a la vez se atienden una
            // después de la otra, y la segunda ya ve completa a la primera.
            $this->lockPlan($stage);
            ExecutionStage::query()->whereKey($stage->id)->where('estado', StageStatus::Running)
                ->update(['estado' => StageStatus::Completed, 'respuesta' => $answer, 'terminada_en' => now()]);
            $this->enqueueReady($stage->plan);
            $unfinished = $stage->plan->stages()->whereNot('estado', StageStatus::Completed)->exists();
            if (! $unfinished) {
                ExecutionPlan::query()->whereKey($stage->plan_id)->where('estado', PlanStatus::Running)->update(['estado' => PlanStatus::Completed]);
            }
        });
    }
    /** Las etapas que corren siguen hasta terminar; las que esperaban se cancelan. */
    public function fail(ExecutionStage $stage, string $reason): void
    {
        $failed = 0;
        DB::transaction(function () use ($stage, $reason, &$failed) {
            $this->lockPlan($stage);
            $failed = ExecutionStage::query()->whereKey($stage->id)->whereIn('estado', [StageStatus::Queued, StageStatus::Running, StageStatus::Retrying])
                ->update(['estado' => StageStatus::Failed, 'terminada_en' => now(), 'proximo_reintento_en' => null, 'error' => $reason]);
            $stage->plan->stages()->where('estado', StageStatus::Pending)->update(['estado' => StageStatus::Cancelled]);
            ExecutionPlan::query()->whereKey($stage->plan_id)->update(['estado' => PlanStatus::Failed]);
        });
        if ($failed === 1) {
            $this->activity->record($stage->refresh(), 'error', ['message' => $reason]);
        }
    }
    private function enqueueReady(ExecutionPlan $plan): void
    {
        $stages = $plan->stages()->get(['id', 'etapa_id', 'estado', 'depende_de']);
        $completed = $stages->where('estado', StageStatus::Completed)->pluck('etapa_id')->all();
        foreach ($stages->where('estado', StageStatus::Pending) as $stage) {
            if (array_diff($stage->depende_de, $completed) !== []) {
                continue;
            }
            $claimed = ExecutionStage::query()->whereKey($stage->id)->where('estado', StageStatus::Pending)
                ->update(['estado' => StageStatus::Queued]);
            if ($claimed === 1) {
                RunStageJob::dispatch($stage->id, $plan->tenant_id)->afterCommit();
            }
        }
    }
    private function lockPlan(ExecutionStage $stage): void
    {
        ExecutionPlan::query()->whereKey($stage->plan_id)->update(['updated_at' => now()]);
    }
}
