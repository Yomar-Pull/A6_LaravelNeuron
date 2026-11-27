<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ExecutionPlanResource;
use App\Models\Conversation;
use App\Models\ExecutionPlan;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** Los planes aprobados de una conversación con el avance de cada etapa, del más reciente al más antiguo. */
class ConversationPlanController extends Controller
{
    public function __invoke(Conversation $conversation): AnonymousResourceCollection
    {
        return ExecutionPlanResource::collection(
            ExecutionPlan::query()
                ->where('conversacion_id', $conversation->id)
                ->with(['stages' => fn ($stages) => $stages->orderBy('created_at')->orderBy('id')])
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get()
        );
    }
}
