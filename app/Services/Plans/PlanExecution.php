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
                        'rutas' => $stage['paths'],
                        'depende_de' => $stage['dependsOn'],
                    ],
                );
            }
            ExecutionPlan::query()->whereKey($plan->id)->where('estado', PlanStatus::Registered)->update(['estado' => PlanStatus::Running]);
            $this->enqueueReady($plan);
        });
    }
    public function begin(ExecutionStage $stage): void
    {
        ExecutionStage::query()->whereKey($stage->id)->where('estado', StageStatus::Queued)
            ->update(['estado' => StageStatus::Running, 'iniciada_en' => now()]);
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
    public function fail(ExecutionStage $stage): void
    {
        DB::transaction(function () use ($stage) {
            $this->lockPlan($stage);
            ExecutionStage::query()->whereKey($stage->id)->whereIn('estado', [StageStatus::Queued, StageStatus::Running])
                ->update(['estado' => StageStatus::Failed, 'terminada_en' => now()]);
            $stage->plan->stages()->where('estado', StageStatus::Pending)->update(['estado' => StageStatus::Cancelled]);
            ExecutionPlan::query()->whereKey($stage->plan_id)->update(['estado' => PlanStatus::Failed]);
        });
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
