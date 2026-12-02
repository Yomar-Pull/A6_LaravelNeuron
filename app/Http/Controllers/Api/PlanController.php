<?php

namespace App\Http\Controllers\Api;

use App\Enums\PlanProposalStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\PlanEventResource;
use App\Http\Resources\PlanResource;
use App\Models\Conversation;
use App\Models\PlanProposal;
use App\Models\StageEvent;
use App\Services\Agent\ConversationTurn;
use App\Services\Agent\NoPendingApproval;
use App\Services\Plans\PlanExecution;
use App\Services\Plans\PlanNotApprovable;
use App\Services\Plans\PlanNotPending;
use App\Services\Plans\PlanNotRunning;
use App\Services\Plans\PlanProposals;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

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

    /** Los planes de una conversación, del más reciente al más antiguo. */
    public function forConversation(Conversation $conversation): AnonymousResourceCollection
    {
        return PlanResource::collection(
            PlanProposal::query()->where('conversacion_id', $conversation->id)->orderByDesc('id')->get()
        );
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
     * @throws PlanNotPending si ya se decidió
     * @throws PlanNotApprovable si un permiso que necesita ya no está
     */
    public function approve(PlanProposal $plan, ConversationTurn $turn, PlanProposals $proposals): PlanResource
    {
        self::ensurePending($plan);
        if (($blocker = $proposals->blocker($plan)) !== null) {
            throw PlanNotApprovable::because($blocker);
        }
        self::decide($turn, $plan, ['id' => $plan->accion_id, 'decision' => 'aprobar']);

        return new PlanResource($plan->refresh());
    }

    /** @throws PlanNotPending si ya se decidió */
    public function reject(Request $request, PlanProposal $plan, ConversationTurn $turn): PlanResource
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        self::ensurePending($plan);
        self::decide($turn, $plan, ['id' => $plan->accion_id, 'decision' => 'rechazar', 'motivo' => $validated['reason'] ?? null]);

        return new PlanResource($plan->refresh());
    }

    /**
     * Interrumpe un plan que está corriendo. Repetirlo responde lo mismo.
     *
     * @throws PlanNotRunning si no está corriendo
     */
    public function cancel(PlanProposal $plan, PlanExecution $execution): PlanResource
    {
        $execution->cancel($plan->execution() ?? throw new PlanNotRunning);

        return new PlanResource($plan);
    }

    private static function ensurePending(PlanProposal $plan): void
    {
        if ($plan->estado !== PlanProposalStatus::Pending) {
            throw new PlanNotPending;
        }
    }

    /**
     * Si la ejecución en pausa ya no espera esta decisión (otra petición la tomó primero), es lo mismo
     * que un plan ya decidido.
     *
     * @param  array{id: string, decision: 'aprobar'|'rechazar', motivo?: ?string}  $decision
     */
    private static function decide(ConversationTurn $turn, PlanProposal $plan, array $decision): void
    {
        try {
            $turn->decide($plan->conversation, [$decision]);
        } catch (NoPendingApproval|ValidationException) {
            throw new PlanNotPending;
        }
    }
}
