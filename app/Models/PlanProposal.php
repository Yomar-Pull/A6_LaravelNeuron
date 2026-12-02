<?php

namespace App\Models;

use App\Enums\PlanProposalStatus;
use Database\Factories\PlanProposalFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un plan que el agente propuso con `registrar_plan`. Mientras está pendiente, la ejecución de NeuronAI
 * de su conversación espera la decisión; aprobado, el mismo plan queda en `planes_ejecucion` con su
 * `pipeline_id` y sus etapas corren en workers.
 */
#[Fillable(['conversacion_id', 'accion_id', 'pipeline_id', 'plan'])]
class PlanProposal extends Model
{
    /** @use HasFactory<PlanProposalFactory> */
    use HasFactory;

    protected $table = 'planes_propuestos';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'plan' => 'array',
            'estado' => PlanProposalStatus::class,
            'decidido_en' => 'datetime',
        ];
    }

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'conversacion_id');
    }

    /** El plan en una línea, como se ve en el chat; sus etapas y los botones van en la tarjeta del frontend. */
    public function summary(): string
    {
        $stages = count($this->plan['stages'] ?? []);

        return "Propongo el plan **{$this->pipeline_id}** (".($stages === 1 ? '1 etapa' : "{$stages} etapas").'). Apruébalo o recházalo, o escribe qué quieres cambiar.';
    }

    /** El plan registrado al aprobarlo, con sus etapas; null mientras no se aprobó. */
    public function execution(): ?ExecutionPlan
    {
        if ($this->estado !== PlanProposalStatus::Approved) {
            return null;
        }

        return ExecutionPlan::query()
            ->where('conversacion_id', $this->conversacion_id)
            ->where('pipeline_id', $this->pipeline_id)
            ->with('stages')
            ->first();
    }
}
