<?php

namespace App\Services\Agent;

use App\Models\Conversation;

/**
 * Para quién corre una ejecución: tenant, usuario y conversación de la sesión de Laravel.
 *
 * Lo fija PHP al arrancar y lo recibe cada herramienta; nunca pasa por JavaScript, así que ni el
 * modelo ni el runtime del agente pueden hacerse pasar por otro usuario.
 */
final readonly class RunContext
{
    public function __construct(
        public string $tenantId,
        public int $userId,
        public string $conversationId,
    ) {}

    public static function for(Conversation $conversation): self
    {
        return new self($conversation->tenant_id, $conversation->user_id, $conversation->id);
    }
}
