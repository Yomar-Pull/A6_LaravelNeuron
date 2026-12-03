<?php

namespace App\Plans;

use App\Plans\Exceptions\PlanRejected;

use App\Models\ExecutionPlan;
use App\Services\Agent\RunContext;

/**
 * Guarda los planes aprobados, uno por `pipelineId` en cada conversación.
 *
 * Si el modelo repite el mismo plan (un reintento), recibe el registro que ya existe; si usa el mismo
 * `pipelineId` para un plan distinto, se rechaza con PLAN_CONFLICTIVO. La huella distingue los dos
 * casos sin importar el orden de las claves del JSON.
 */
final class PlanRegistry
{
    /**
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $validation
     *
     * @throws PlanRejected
     */
    public function register(array $plan, array $validation, RunContext $context): ExecutionPlan
    {
        $fingerprint = self::fingerprint($plan);

        // firstOrCreate busca y, si no está, inserta; si otro turno lo inserta a la vez, la restricción
        // única decide y se relee (con savepoint, así también sirve dentro de una transacción).
        $record = ExecutionPlan::query()->firstOrCreate(
            ['conversacion_id' => $context->conversationId, 'pipeline_id' => $plan['pipelineId']],
            ['huella' => $fingerprint, 'plan' => $plan, 'validacion' => $validation],
        );

        self::ensureSamePlan($record, $fingerprint);

        return $record;
    }

    /**
     * Antes de pedir la aprobación: un plan con el nombre de otro ya registrado nunca se podría registrar.
     *
     * @param  array<string, mixed>  $plan
     *
     * @throws PlanRejected
     */
    public function ensureRegistrable(array $plan, RunContext $context): void
    {
        $record = ExecutionPlan::query()
            ->where('conversacion_id', $context->conversationId)
            ->where('pipeline_id', $plan['pipelineId'])
            ->first();
        if ($record !== null) {
            self::ensureSamePlan($record, self::fingerprint($plan));
        }
    }

    private static function ensureSamePlan(ExecutionPlan $record, string $fingerprint): void
    {
        if (! hash_equals($record->huella, $fingerprint)) {
            throw new PlanRejected('PLAN_CONFLICTIVO', 'Ese pipelineId ya tiene otro plan registrado en esta conversación; usa un identificador nuevo.', ['pipelineId' => $record->pipeline_id]);
        }
    }

    /**
     * sha256 del JSON con las claves de cada objeto ordenadas; las listas conservan su orden.
     *
     * @param  array<string, mixed>  $plan
     */
    public static function fingerprint(array $plan): string
    {
        return hash('sha256', json_encode(self::sortKeys($plan), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sortKeys(...), $value);
    }
}
