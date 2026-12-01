<?php

namespace Database\Factories;

use App\Models\Conversation;
use App\Models\PlanProposal;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Un plan propuesto y pendiente, de una etapa. Solo sirve para leerlo: aprobarlo necesita la ejecución
 * en pausa de NeuronAI, que únicamente crea un turno real del agente.
 *
 * @extends Factory<PlanProposal>
 */
class PlanProposalFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        $pipelineId = 'plan-'.fake()->unique()->numberBetween(1, 9999);

        return [
            'tenant_id' => fn (array $attributes) => Conversation::withoutTenantScope()->findOrFail($attributes['conversacion_id'])->tenant_id,
            'conversacion_id' => Conversation::factory(),
            'accion_id' => 'call-'.fake()->unique()->numberBetween(1, 9999),
            'pipeline_id' => $pipelineId,
            'plan' => ['pipelineId' => $pipelineId, 'stages' => [
                ['id' => 'web', 'prompt' => 'Actualiza el formulario', 'agent' => 'coder', 'repository' => 'web', 'dependsOn' => [], 'paths' => ['src/']],
            ]],
        ];
    }
}
