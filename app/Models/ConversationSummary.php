<?php

namespace App\Models;

use Database\Factories\ConversationSummaryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * El resumen de los mensajes archivados de una conversación, hasta `ultimo_mensaje_id`. Lo escribe
 * SummarizeConversationJob y lo lee el agente principal.
 */
#[Fillable(['conversacion_id', 'contenido', 'ultimo_mensaje_id'])]
class ConversationSummary extends Model
{
    /** @use HasFactory<ConversationSummaryFactory> */
    use HasFactory;

    protected $table = 'resumenes_conversacion';

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'conversacion_id');
    }
}
