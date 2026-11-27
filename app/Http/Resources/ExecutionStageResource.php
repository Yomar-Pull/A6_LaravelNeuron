<?php

namespace App\Http\Resources;

use App\Models\ExecutionStage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ExecutionStage */
class ExecutionStageResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->etapa_id,
            'agente' => $this->agente,
            'repositorio' => $this->repositorio,
            'dependeDe' => $this->depende_de,
            'estado' => $this->estado,
            'iniciadaEn' => $this->iniciada_en,
            'terminadaEn' => $this->terminada_en,
            'respuesta' => $this->respuesta,
        ];
    }
}
