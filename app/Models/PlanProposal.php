<?php

namespace App\Models;

use App\Enums\PlanProposalStatus;
use App\Plans\PlanRegistry;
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

    /** El plan entero en Markdown, como se ve en el chat: cada etapa con todos sus datos. */
    public function text(): string
    {
        $parts = ["## Plan propuesto: {$this->pipeline_id}"];
        foreach ($this->plan['stages'] ?? [] as $index => $stage) {
            $after = $stage['dependsOn'] ?? [];
            $parts[] = '### Etapa '.($index + 1).": {$stage['id']}";
            $parts[] = implode("\n", [
                "- **Agente:** {$stage['agent']}",
                "- **Repositorio:** {$stage['repository']}",
                '- **Acceso:** '.(($stage['access'] ?? 'escribir') === 'leer' ? 'solo leer' : 'leer y escribir'),
                '- **Rutas:** '.implode(', ', array_map(fn (string $path) => "`{$path}`", $stage['paths'] ?? [])),
                '- **Empieza:** '.($after === [] ? 'al aprobar el plan' : 'cuando termine '.implode(', ', $after)),
            ]);
            $parts[] = "**Tarea:**\n\n{$stage['prompt']}";
        }
        $parts[] = 'Apruébalo para ejecutarlo, recházalo o escribe qué quieres cambiar.';

        return implode("\n\n", $parts);
    }

    /**
     * El plan registrado al aprobarlo, con sus etapas; null mientras no se aprobó. Si su conversación ya
     * trae sus planes registrados (un listado), lo busca entre ellos sin consultar.
     */
    public function execution(): ?ExecutionPlan
    {
        if ($this->estado !== PlanProposalStatus::Approved) {
            return null;
        }
        // Otro plan con el mismo nombre no es este.
        $fingerprint = PlanRegistry::fingerprint($this->plan);
        if ($this->relationLoaded('conversation') && $this->conversation->relationLoaded('executionPlans')) {
            return $this->conversation->executionPlans
                ->first(fn (ExecutionPlan $execution) => $execution->pipeline_id === $this->pipeline_id && $execution->huella === $fingerprint);
        }

        return ExecutionPlan::query()
            ->where('conversacion_id', $this->conversacion_id)
            ->where('pipeline_id', $this->pipeline_id)
            ->where('huella', $fingerprint)
            ->with('stages')
            ->first();
    }
}
