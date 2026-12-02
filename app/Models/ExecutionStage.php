<?php

namespace App\Models;

use App\Enums\StageStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una etapa de un plan aprobado: la ejecuta un agente en su propio hilo, dentro de un worker. */
#[Fillable(['plan_id', 'etapa_id', 'agente', 'repositorio', 'prompt', 'acceso', 'rutas', 'depende_de'])]
class ExecutionStage extends Model
{
    use BelongsToTenant, HasUlids;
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
    /** @return BelongsTo<ExecutionPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(ExecutionPlan::class, 'plan_id');
    }
}
