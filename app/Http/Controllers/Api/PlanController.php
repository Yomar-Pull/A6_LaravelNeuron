<?php

namespace App\Http\Controllers\Api;

use App\Enums\PlanProposalStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\PlanEventResource;
use App\Http\Resources\PlanResource;
use App\Models\Conversation;
use App\Models\PlanProposal;
use App\Models\StageEvent;
use App\Neuron\ConversationTurn;
use App\Plans\Exceptions\PlanError;
use App\Plans\PlanExecution;
use App\Plans\PlanProposals;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Log;

/**
 * Los planes del contrato del frontend: verlos, aprobarlos, rechazarlos e interrumpirlos. Solo los del dueño de la
 * conversación (PlanProposalPolicy responde 404 a cualquier otro).
 *
 * Decidir retoma el turno en pausa de NeuronAI: al aprobar, el plan
 * se valida otra vez, se registra y sus etapas se encolan; al rechazar, el modelo recibe el motivo. La
 * respuesta del agente que sigue a la decisión queda en el historial de la conversación.
 */
class PlanController extends Controller
{
    public function show(PlanProposal $plan): PlanResource
    {
        return new PlanResource($plan);
    }

    /**
     * Los planes de una conversación, del más reciente al más antiguo. Sus planes registrados y sus etapas
     * se cargan de una vez, y cada plan recibe esta conversación (chaperone): no consulta por cada plan.
     */
    public function forConversation(Conversation $conversation): AnonymousResourceCollection
    {
        $conversation->load('executionPlans.stages');

        return PlanResource::collection($conversation->planProposals()->chaperone()->orderByDesc('id')->get());
    }

    /** Lo que hicieron los agentes del plan después del evento `after`, en orden y hasta 500 por vez. */
    public function events(Request $request, PlanProposal $plan): AnonymousResourceCollection
    {
        $validated = $request->validate(['after' => ['nullable', 'integer', 'min:0']]);
        $execution = $plan->execution();

        return PlanEventResource::collection($execution === null ? [] : StageEvent::query()
            ->where('plan_id', $execution->id)
            ->where('id', '>', $validated['after'] ?? 0)
            ->with('stage')
            ->orderBy('id')
            ->limit(500)
            ->get());
    }

    /**
     * @throws PlanError si ya se decidió, o si un permiso que necesita ya no está
     */
    public function approve(PlanProposal $plan, ConversationTurn $turn, PlanProposals $proposals): PlanResource
    {
        self::ensurePending($plan);
        if (($blocker = $proposals->blocker($plan)) !== null) {
            Log::info('Plan rechazado', [
                'tenant' => tenant('id'),
                'usuario' => $plan->conversation->user_id,
                'conversacion' => $plan->conversacion_id,
                'pipeline' => $plan->pipeline_id,
                'momento' => 'aprobar',
                'codigo' => $blocker->errorCode,
                'detalles' => $blocker->details,
            ]);

            throw PlanError::notApprovable($blocker);
        }
        $turn->decide($plan->conversation, [['id' => $plan->accion_id, 'decision' => 'aprobar']]);

        return new PlanResource($plan->refresh());
    }

    /** @throws PlanError si ya se decidió */
    public function reject(Request $request, PlanProposal $plan, ConversationTurn $turn): PlanResource
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        self::ensurePending($plan);
        $turn->decide($plan->conversation, [['id' => $plan->accion_id, 'decision' => 'rechazar', 'motivo' => $validated['reason'] ?? null]]);

        return new PlanResource($plan->refresh());
    }

    /**
     * Interrumpe un plan que está corriendo. Repetirlo responde lo mismo.
     *
     * @throws PlanError si no está corriendo
     */
    public function cancel(PlanProposal $plan, PlanExecution $execution): PlanResource
    {
        $execution->cancel($plan->execution() ?? throw PlanError::notRunning());

        return new PlanResource($plan);
    }

    private static function ensurePending(PlanProposal $plan): void
    {
        if ($plan->estado !== PlanProposalStatus::Pending) {
            throw PlanError::notPending();
        }
    }
}
