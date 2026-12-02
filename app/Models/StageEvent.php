<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Algo que pasó en una etapa (empezó, pensó, escribió, usó una herramienta, reintenta, falló). */
#[Fillable(['plan_id', 'etapa_ejecucion_id', 'intento', 'tipo', 'herramienta', 'detalle'])]
class StageEvent extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $table = 'eventos_etapa';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['detalle' => 'array', 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<ExecutionStage, $this> */
    public function stage(): BelongsTo
    {
        return $this->belongsTo(ExecutionStage::class, 'etapa_ejecucion_id');
    }
}
