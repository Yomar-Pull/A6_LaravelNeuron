<?php

namespace App\Services\Agent;

use App\Models\Conversation;

/**
 * Para quién corre una ejecución: usuario y conversación, tomados de la conversación.
 *
 * Lo fija Laravel al armar el agente y lo recibe cada herramienta; nunca sale de los argumentos del
 * modelo, así que el modelo no puede hacerse pasar por otro usuario.
 */
final readonly class RunContext
{
    public function __construct(
        public int $userId,
        public string $conversationId,
    ) {}

    public static function for(Conversation $conversation): self
    {
        return new self($conversation->user_id, $conversation->id);
    }
}
