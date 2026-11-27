<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Database\Factories\AgentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** Un agente al que el orquestador puede delegar una etapa del plan. */
#[Fillable(['slug', 'descripcion'])]
class Agent extends Model
{
    /** @use HasFactory<AgentFactory> */
    use BelongsToTenant, HasFactory;

    protected $table = 'agentes';
}
