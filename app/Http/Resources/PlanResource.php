<?php

namespace App\Http\Resources;

use App\Enums\PlanProposalStatus;
use App\Enums\PlanStatus;
use App\Enums\StageStatus;
use App\Models\ExecutionPlan;
use App\Models\ExecutionStage;
use App\Models\PlanProposal;
use App\Services\Plans\PermissionCatalog;
use App\Services\Plans\PlanProposals;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Un plan con la forma del contrato del frontend (docs/api.md de A5). Pendiente o rechazado, sale de
 * lo que propuso el agente; aprobado, su estado y el de sus tareas salen del ExecutionPlan y sus etapas.
 *
 * Diferencias con A5, que el contrato permite (solo se agregan campos o valores):
 * - Las tareas de A6 no tienen `area`, rama ni pull request: van en null.
 * - Cada tarea agrega `paths` (las rutas permitidas) y el estado `cancelled` (otra etapa falló o se interrumpió el plan).
 * - Un plan interrumpido tiene el estado `cancelled`.
 *
 * @mixin PlanProposal
 */
class PlanResource extends JsonResource
{
    /** Los de RunStageJob::$maxExceptions. */
    private const MAX_ATTEMPTS = 3;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $execution = $this->execution();
        $stages = $execution?->stages->keyBy('etapa_id');

        return [
            'id' => $this->id,
            'conversationId' => $this->conversacion_id,
            'title' => $this->pipeline_id,
            'summary' => null,
            'status' => $this->status($execution),
            'canApprove' => $this->estado === PlanProposalStatus::Pending && app(PlanProposals::class)->blocker($this->resource) === null,
            'rejectionReason' => $this->motivo,
            'decidedAt' => $this->decidido_en?->toIso8601String(),
            'finishedAt' => $this->finishedAt($execution),
            'createdAt' => $this->created_at?->toIso8601String(),
            'tasks' => array_map(fn (array $task) => self::task($task, $stages?->get($task['id'])), $this->plan['stages'] ?? []),
        ];
    }
    private function status(?ExecutionPlan $execution): string
    {
        return match ($this->estado) {
            PlanProposalStatus::Pending => 'pending_approval',
            PlanProposalStatus::Rejected => 'rejected',
            // Aprobado sin registro: la segunda validación lo rechazó al ejecutar la aprobación.
            PlanProposalStatus::Approved => match ($execution?->estado) {
                null, PlanStatus::Failed => 'failed',
                PlanStatus::Registered => 'approved',
                PlanStatus::Running => 'running',
                PlanStatus::Completed => 'completed',
                PlanStatus::Cancelled => 'cancelled',
            },
        };
    }
    private function finishedAt(?ExecutionPlan $execution): ?string
    {
        if (! in_array($execution?->estado, [PlanStatus::Completed, PlanStatus::Failed, PlanStatus::Cancelled], true)) {
            return null;
        }

        return ($execution->stages->max('terminada_en') ?? $execution->updated_at)?->toIso8601String();
    }
    /**
     * @param  array<string, mixed>  $task  la etapa tal como la propuso el agente
     * @return array<string, mixed>
     */
    private static function task(array $task, ?ExecutionStage $stage): array
    {
        return [
            'key' => $task['id'],
            'agent' => $task['agent'],
            'repository' => $task['repository'],
            'action' => ($task['access'] ?? 'escribir') === 'leer' ? PermissionCatalog::READ : PermissionCatalog::WRITE,
            'area' => null,
            'instructions' => $task['prompt'],
            'integratesWith' => $task['dependsOn'] ?? [],
            'paths' => $task['paths'] ?? [],
            'handoff' => null,
            'status' => match ($stage?->estado) {
                null, StageStatus::Pending, StageStatus::Queued => 'pending',
                StageStatus::Running => 'running',
                StageStatus::Retrying => 'retrying',
                StageStatus::Completed => 'completed',
                StageStatus::Failed => 'failed',
                StageStatus::Cancelled => 'cancelled',
            },
            'phase' => $stage?->estado === StageStatus::Running ? 'working' : null,
            'attempts' => $stage?->intentos ?? 0,
            'maxAttempts' => self::MAX_ATTEMPTS,
            'nextRetryAt' => $stage?->proximo_reintento_en?->toIso8601String(),
            'branch' => null,
            'pullRequestUrl' => null,
            'summary' => $stage?->respuesta,
            'error' => $stage?->error,
        ];
    }
}
