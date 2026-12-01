<?php

namespace App\Http\Resources\Frontend;

use App\Models\AiKey;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Una clave de IA con la forma del contrato del frontend (docs/api.md de A5). La clave real nunca sale:
 * solo `maskedKey`. En A6 todas son personales (`PERSONAL`) y del propio usuario.
 *
 * @mixin AiKey
 */
class ApiKeyResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'category' => 'PERSONAL',
            'provider' => $this->proveedor,
            'label' => $this->etiqueta,
            'maskedKey' => $this->masked(),
            'url' => $this->url,
            // Agregado al contrato de A5: el modelo propio de la clave (null: el de su proveedor).
            'model' => $this->modelo,
            'isEnabled' => $this->habilitada,
            'isInvalid' => $this->invalida,
            'isOwner' => true,
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }
}
