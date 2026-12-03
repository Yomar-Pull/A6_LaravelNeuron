<?php

namespace App\Neuron;

use App\Enums\PlanStatus;
use App\Models\AgentRun;
use App\Models\Conversation;
use App\Models\ExecutionPlan;
use App\Models\ExecutionStage;
use App\Neuron\Exceptions\ConversationError;
use App\Plans\Exceptions\PlanError;
use App\Plans\PlanExecution;
use Illuminate\Contracts\Cache\LockTimeoutException;
use NeuronAI\Workflow\Persistence\EloquentPersistence;
use NeuronAI\Workflow\WorkflowEngine;
use NeuronAI\Workflow\WorkflowStatus;

/**
 * Borra una conversación aunque esté trabajando: detiene su respuesta y sus planes, espera a que
 * terminen de detenerse y recién entonces la borra. Así nadie escribe en ella después.
 */
final readonly class ConversationRemoval
{
    /** Lo que se espera, como máximo, a la respuesta y después a las etapas. */
    private const WAIT_SECONDS = 5;

    public function __construct(private PlanExecution $plans) {}

    /** @throws ConversationError si algo no se detuvo a tiempo: no se borra nada, pero lo detenido queda detenido */
    public function remove(Conversation $conversation): void
    {
        StopSignal::request($conversation->getKey());
        try {
            // Con el lock no empieza otro turno ni se aprueba otro plan mientras se borra.
            ConversationTurn::lock($conversation, 60)->block(self::WAIT_SECONDS, function () use ($conversation): void {
                $this->interruptPlans($conversation);
                retry(self::WAIT_SECONDS * 2, fn () => self::ensureStagesStopped($conversation), 500, fn ($error) => $error instanceof ConversationError);
                $conversation->delete();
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
    private static function ensureStagesStopped(Conversation $conversation): void
    {
        $engine = new WorkflowEngine(new EloquentPersistence(AgentRun::class));
        foreach (ExecutionStage::query()->ofConversation($conversation)->pluck('id') as $thread) {
            $run = $engine->inspect($thread);
            // Con la reserva vencida, el worker murió: ya no escribe.
            if ($run?->status === WorkflowStatus::Running && $run->leaseExpiresAt > time()) {
                throw ConversationError::stillStopping();
            }
        }
    }
}
