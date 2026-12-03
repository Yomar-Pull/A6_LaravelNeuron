<?php

namespace App\Models;

use App\Enums\StageStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una etapa de un plan aprobado: la ejecuta un agente en su propio hilo, dentro de un worker. */
#[Fillable(['plan_id', 'etapa_id', 'agente', 'repositorio', 'prompt', 'acceso', 'rutas', 'depende_de'])]
class ExecutionStage extends Model
{
    use HasUlids;
    protected $table = 'etapas_ejecucion';
    protected function casts(): array
    {
        return [
            'rutas' => 'array',
            'depende_de' => 'array',
            'estado' => StageStatus::class,
            'iniciada_en' => 'datetime',
            'proximo_reintento_en' => 'datetime',
            'terminada_en' => 'datetime',
        ];
    }
    /** Las etapas de todos los planes de una conversación. @param  Builder<self>  $query */
    #[Scope]
    protected function ofConversation(Builder $query, Conversation $conversation): void
    {
        $query->whereHas('plan', fn (Builder $plan) => $plan->where('conversacion_id', $conversation->getKey()));
    }

    /** @return BelongsTo<ExecutionPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(ExecutionPlan::class, 'plan_id');
    }
}
