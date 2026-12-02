<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Un registro del estado de una ejecución del agente, escrito por EloquentPersistence de NeuronAI.
 * Sin casts: NeuronAI guarda partition y key en hexadecimal y value en base64, y los lee tal cual.
 */
#[Fillable(['partition', 'key', 'value'])]
class AgentRun extends Model
{
    protected $table = 'ejecuciones_agente';
}
