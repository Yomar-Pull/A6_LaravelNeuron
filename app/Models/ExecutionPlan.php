<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** Un plan que el agente propuso y Laravel aprobó; todavía no se ejecuta. */
#[Fillable(['conversacion_id', 'pipeline_id', 'huella', 'plan', 'validacion'])]
class ExecutionPlan extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'planes_ejecucion';

    protected function casts(): array
    {
        return [
            'plan' => 'array',
            'validacion' => 'array',
        ];
    }
}
