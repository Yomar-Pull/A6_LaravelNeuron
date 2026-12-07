<?php

namespace App\Plans;

use App\Enums\PlanStatus;
use App\Enums\StageStatus;
use App\Jobs\RunStageJob;
use App\Models\ExecutionPlan;
use App\Models\ExecutionStage;
use App\Neuron\StageActivity;
use App\Neuron\StopSignal;
use App\Plans\Exceptions\PlanError;
use Illuminate\Support\Facades\DB;

/**
 * Lleva un plan aprobado de principio a fin: crea sus etapas, encola las que no esperan a nadie y,
 * cada vez que una termina, encola las que ya tienen todas sus dependencias completas. Las etapas
 * encoladas a la vez corren a la vez, cada una en su worker. No usa NeuronAI: solo registra el avance
 * (StageActivity) y avisa a las etapas que deben detenerse (StopSignal).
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
    /**
     * Interrumpe el plan: las etapas que no terminaron quedan canceladas y las terminadas no cambian.
     * Repetirlo no hace nada. Una etapa que un worker termina después ya no cambia su estado.
     *
     * @throws PlanError si ya terminó o todavía no empieza
     */
    public function cancel(ExecutionPlan $plan): void
    {
        DB::transaction(function () use ($plan) {
            // Bloquea el plan, como complete() y fail(): no se cruza con una etapa que termina a la vez.
            $cancelled = ExecutionPlan::query()->whereKey($plan->id)->where('estado', PlanStatus::Running)
                ->update(['estado' => PlanStatus::Cancelled]);
            if ($cancelled === 0) {
                if ($plan->refresh()->estado === PlanStatus::Cancelled) {
                    return;
                }
                throw PlanError::notRunning();
            }
            $plan->stages()
                ->whereIn('estado', [StageStatus::Pending, StageStatus::Queued, StageStatus::Running, StageStatus::Retrying])
                ->update(['estado' => StageStatus::Cancelled, 'terminada_en' => now(), 'proximo_reintento_en' => null]);
        });
        // Después de guardarlo: una etapa que ve el aviso tiene que encontrarse ya cancelada en la base.
        StopSignal::request($plan->id);
    }
    /** Empieza un intento de la etapa; false si se canceló antes de empezar. */
    public function begin(ExecutionStage $stage): bool
    {
        $started = ExecutionStage::query()->whereKey($stage->id)->whereIn('estado', [StageStatus::Queued, StageStatus::Retrying])
            ->update(['estado' => StageStatus::Running, 'proximo_reintento_en' => null, 'iniciada_en' => $stage->iniciada_en ?? now()]);
        $counted = ExecutionStage::query()->whereKey($stage->id)->where('estado', StageStatus::Running)->increment('intentos');
        $stage->refresh();
        if ($started === 1) {
            $this->activity->record($stage, 'phase', ['phase' => 'working']);
        }

        return $counted === 1;
    }
    /** Otro worker ya tenía la etapa: este intento no llegó a empezar. */
    public function undoAttempt(ExecutionStage $stage): void
    {
        ExecutionStage::query()->whereKey($stage->id)->where('intentos', '>', 0)->decrement('intentos');
    }
    /**
     * El intento falló. Si le quedan intentos, la etapa espera el siguiente, que la cola correrá en
     * `$seconds` segundos, y devuelve true; false si era el último.
     */
    public function retrying(ExecutionStage $stage, int $seconds, int $maxAttempts): bool
    {
        if ($stage->intentos >= $maxAttempts) {
            return false;
        }
        $retrying = ExecutionStage::query()->whereKey($stage->id)->where('estado', StageStatus::Running)
            ->update(['estado' => StageStatus::Retrying, 'proximo_reintento_en' => now()->addSeconds($seconds)]);
        if ($retrying === 1) {
            $this->activity->record($stage, 'retry', ['next' => $stage->intentos + 1, 'of' => $maxAttempts, 'seconds' => $seconds]);
        }

        return true;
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
            $this->settle($stage);
        });
    }
    /** Las etapas que corren siguen hasta terminar; las que esperaban se cancelan. El plan falla cuando terminan. */
    public function fail(ExecutionStage $stage, string $reason): void
    {
        $failed = 0;
        DB::transaction(function () use ($stage, $reason, &$failed) {
            $this->lockPlan($stage);
            $failed = ExecutionStage::query()->whereKey($stage->id)->whereIn('estado', [StageStatus::Queued, StageStatus::Running, StageStatus::Retrying])
                ->update(['estado' => StageStatus::Failed, 'terminada_en' => now(), 'proximo_reintento_en' => null, 'error' => $reason]);
            $stage->plan->stages()->where('estado', StageStatus::Pending)->update(['estado' => StageStatus::Cancelled]);
            $this->settle($stage);
        });
        if ($failed === 1) {
            $this->activity->record($stage->refresh(), 'error', ['message' => $reason]);
        }
    }
    /**
     * Despacha otra vez el job de cada etapa encolada. RunStageJob es único por etapa (ShouldBeUnique): si
     * su job sigue en la cola, no se despacha otro; solo sale el de las que lo perdieron.
     */
    public function requeueLost(): void
    {
        foreach (ExecutionStage::query()->where('estado', StageStatus::Queued)->pluck('id') as $id) {
            RunStageJob::dispatch($id);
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
                RunStageJob::dispatch($stage->id)->afterCommit();
            }
        }
    }
    /**
     * El plan termina cuando no le queda ninguna etapa por correr: completado si se completaron todas; si no,
     * fallido. Mientras una etapa corre, el plan sigue en curso aunque otra ya haya fallado: así no se muestra
     * terminado con una etapa trabajando, y todavía se puede interrumpir. Uno interrumpido sigue cancelado.
     */
    private function settle(ExecutionStage $stage): void
    {
        $stages = $stage->plan->stages();
        if ($stages->clone()->whereIn('estado', [StageStatus::Pending, StageStatus::Queued, StageStatus::Running, StageStatus::Retrying])->exists()) {
            return;
        }
        $failed = $stages->clone()->whereNot('estado', StageStatus::Completed)->exists();
        ExecutionPlan::query()->whereKey($stage->plan_id)->where('estado', PlanStatus::Running)
            ->update(['estado' => $failed ? PlanStatus::Failed : PlanStatus::Completed]);
    }
    private function lockPlan(ExecutionStage $stage): void
    {
        ExecutionPlan::query()->whereKey($stage->plan_id)->update(['updated_at' => now()]);
    }
}
