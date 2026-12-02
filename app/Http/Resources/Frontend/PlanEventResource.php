<?php

namespace App\Http\Resources\Frontend;

use App\Models\StageEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Un evento de una etapa con la forma del contrato del frontend (docs/api.md de A5).
 *
 * @mixin StageEvent
 */
class PlanEventResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'task' => $this->stage->etapa_id,
            'attempt' => $this->intento,
            'type' => $this->tipo,
            'tool' => $this->herramienta,
            'summary' => null,
            'detail' => $this->detalle,
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
