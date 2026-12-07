<?php

namespace App\Plans;

use App\Enums\PlanProposalStatus;
use App\Models\Conversation;
use App\Models\PlanProposal;
use App\Permissions\UserCatalog;
use App\Plans\Exceptions\PlanRejected;
use Carbon\CarbonInterface;
use NeuronAI\Agent\Interrupt\Action;

/**
 * Los planes propuestos de cada conversación: se anotan cuando el turno queda en pausa esperando la
 * decisión del usuario y se marcan cuando decide. No conoce NeuronAI más allá de sus Action.
 */
final readonly class PlanProposals
{
    /** El nombre de la herramienta del plan (resources/orquestador/herramienta-plan.json). */
    public const TOOL = 'registrar_plan';

    public function __construct(private UserCatalog $catalog, private PlanValidator $validator) {}

    /**
     * Anota los planes que esperan aprobación. Repetible: un turno que se lee dos veces no los duplica.
     *
     * @param  list<Action>  $pending
     * @return array<string, PlanProposal> por id de la acción
     */
    public function record(Conversation $conversation, array $pending): array
    {
        $proposals = [];
        foreach ($pending as $action) {
            if ($action->name !== self::TOOL) {
                continue;
            }
            $proposals[$action->id] = PlanProposal::query()->firstOrCreate(
                ['conversacion_id' => $conversation->id, 'accion_id' => $action->id],
                ['pipeline_id' => (string) ($action->inputs['pipelineId'] ?? ''), 'plan' => $action->inputs],
            );
        }

        return $proposals;
    }

    /**
     * Marca los planes que el usuario decidió, con la hora en que decidió si viene (si no, la de ahora).
     *
     * @param  list<array{id: string, decision: 'aprobar'|'rechazar', motivo?: ?string, decidido_en?: CarbonInterface}>  $decisions
     */
    public function decided(Conversation $conversation, array $decisions): void
    {
        foreach ($decisions as $decision) {
            $approved = $decision['decision'] === 'aprobar';
            PlanProposal::query()
                ->where('conversacion_id', $conversation->id)
                ->where('accion_id', $decision['id'])
                ->where('estado', PlanProposalStatus::Pending)
                ->update([
                    'estado' => $approved ? PlanProposalStatus::Approved : PlanProposalStatus::Rejected,
                    'motivo' => $approved ? null : ($decision['motivo'] ?? null),
                    'decidido_en' => $decision['decidido_en'] ?? now(),
                ]);
        }
    }

    /** Por qué el plan ya no se puede aprobar con los permisos vigentes del dueño, o null si se puede. */
    public function blocker(PlanProposal $plan): ?PlanRejected
    {
        $conversation = $plan->conversation;
        try {
            $this->validator->validate($plan->plan, $this->catalog->for($conversation->user_id), approving: true);
        } catch (PlanRejected $rejection) {
            return $rejection;
        }

        return null;
    }
}
