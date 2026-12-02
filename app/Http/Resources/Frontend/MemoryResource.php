<?php

namespace App\Http\Resources\Frontend;

use App\Models\Memory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Una memoria del usuario con los campos del contrato del frontend (los mismos que GET /api/me/memories
 * de Laravel AI SDK). En A6 toda memoria la guarda el agente cuando el usuario lo pide: `source` es
 * siempre USER y no hay `planId`.
 *
 * @mixin Memory
 */
class MemoryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'content' => $this->contenido,
            'repository' => $this->repositorio,
            'source' => 'USER',
            'conversationId' => $this->conversacion_id,
            'planId' => null,
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }
}
