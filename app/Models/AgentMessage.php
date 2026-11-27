<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Un mensaje del historial de un hilo del agente, escrito por EloquentMessageStore de NeuronAI.
 * El hilo de una conversación es su id. El tenant lo pone el contexto, como en el resto de modelos.
 */
#[Fillable(['thread_id', 'message_id', 'role', 'content', 'meta', 'archived_at'])]
class AgentMessage extends Model
{
    use BelongsToTenant;
    protected $table = 'mensajes_agente';
    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['content' => 'array', 'meta' => 'array', 'archived_at' => 'datetime'];
    }
}
