<?php

namespace App\Neuron;

use App\Enums\PlanStatus;
use App\Models\Conversation;
use App\Models\ExecutionPlan;
use App\Models\ExecutionStage;
use App\Neuron\Agents\StageAgent;
use App\Neuron\Exceptions\ConversationError;
use App\Plans\Exceptions\PlanError;
use App\Plans\PlanExecution;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\DB;

/**
 * Borra una conversación aunque esté trabajando: detiene su respuesta y sus planes, espera a que
 * terminen de detenerse y recién entonces la borra. Así nadie escribe en ella después.
 */
final readonly class ConversationRemoval
{
    /** Lo que se espera, como máximo, a la respuesta y después a las etapas. */
    private const WAIT_SECONDS = 5;

    public function __construct(private PlanExecution $plans, private StageAgent $agents) {}

    /** @throws ConversationError si algo no se detuvo a tiempo: no se borra nada, pero lo detenido queda detenido */
    public function remove(Conversation $conversation): void
    {
        StopSignal::request($conversation->getKey());
        try {
            // Con el lock no empieza otro turno ni se aprueba otro plan mientras se borra.
            ConversationTurn::lock($conversation, 60)->block(self::WAIT_SECONDS, function () use ($conversation): void {
                $this->interruptPlans($conversation);
                retry(self::WAIT_SECONDS * 2, fn () => $this->ensureStagesStopped($conversation), 500, fn ($error) => $error instanceof ConversationError);
                // En una transacción, con lo que el observer borra de NeuronAI: o se borra todo o nada.
                DB::transaction(fn () => $conversation->delete());
            });
        } catch (LockTimeoutException) {
            throw ConversationError::stillStopping();
        }
    }

    private function interruptPlans(Conversation $conversation): void
    {
        $running = ExecutionPlan::query()->where('conversacion_id', $conversation->getKey())->where('estado', PlanStatus::Running)->get();
        foreach ($running as $plan) {
            try {
                $this->plans->cancel($plan);
            } catch (PlanError) {
                // Terminó justo ahora: no hay nada que interrumpir.
            }
        }
    }

    /** @throws ConversationError si un worker todavía ejecuta una etapa */
    private function ensureStagesStopped(Conversation $conversation): void
    {
        foreach (ExecutionStage::query()->ofConversation($conversation)->pluck('id') as $thread) {
            // Con la reserva vencida, el worker murió: ya no escribe.
            if (StageAgent::isLive($this->agents->for($thread)->inspect())) {
                throw ConversationError::stillStopping();
            }
        }
    }
}
