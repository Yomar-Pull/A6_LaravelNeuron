<?php

namespace App\Models;

use App\Enums\PlanStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Un plan que el agente propuso, Laravel validó y el usuario aprobó; sus etapas corren en workers. */
#[Fillable(['conversacion_id', 'pipeline_id', 'huella', 'plan', 'validacion'])]
class ExecutionPlan extends Model
{
    use HasUlids;

    protected $table = 'planes_ejecucion';

    protected function casts(): array
    {
        return [
            'plan' => 'array',
            'validacion' => 'array',
            'estado' => PlanStatus::class,
        ];
    }

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'conversacion_id');
    }

    /** @return HasMany<ExecutionStage, $this> */
    public function stages(): HasMany
    {
        return $this->hasMany(ExecutionStage::class, 'plan_id');
    }
}
