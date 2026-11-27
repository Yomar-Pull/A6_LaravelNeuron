<?php

namespace App\Http\Resources;

use App\Models\ExecutionPlan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ExecutionPlan */
class ExecutionPlanResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'pipelineId' => $this->pipeline_id,
            'estado' => $this->estado,
            'creadoEn' => $this->created_at,
            'etapas' => ExecutionStageResource::collection($this->whenLoaded('stages')),
        ];
    }
}
