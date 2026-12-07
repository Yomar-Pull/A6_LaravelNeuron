<?php

namespace App\Events;

use App\Broadcasting\UserChannel;
use App\Http\Resources\PlanEventResource;
use App\Models\PlanProposal;
use App\Models\StageEvent;
use App\Models\User;
use App\Plans\PlanRegistry;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Un evento nuevo de un plan, solo por el canal privado de su dueño. Si el servidor de WebSockets
 * falla, la etapa sigue: el frontend también lo pide con GET /api/plans/{id}/events.
 */
final class PlanActivity implements ShouldBroadcastNow, ShouldRescue
{
    use Dispatchable;

    public function __construct(public readonly StageEvent $event) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel(UserChannel::name($this->owner()))];
    }

    public function broadcastAs(): string
    {
        return 'plan.activity';
    }

    /** @return array{planId: int, event: array<string, mixed>} */
    public function broadcastWith(): array
    {
        return ['planId' => $this->planId(), 'event' => (new PlanEventResource($this->event))->resolve()];
    }

    /**
     * Sin un servidor de WebSockets no hay a quién avisar (el driver `log` copiaría todo al log) y no se
     * consulta nada; tampoco si el plan o su dueño ya no existen, ni si su cuenta o su empresa están
     * suspendidas: una suscripción que abrió antes de la suspensión no recibe nada más.
     */
    public function broadcastWhen(): bool
    {
        return ! in_array(config('broadcasting.default'), ['log', 'null', null], true)
            && $this->owner()?->isActive() === true
            && $this->planId() !== null;
    }

    /**
     * El dueño del plan, leído de nuevo: la etapa lo tiene cargado desde que empezó y no vería una
     * suspensión de mitad de etapa.
     */
    private function owner(): ?User
    {
        return once(fn () => User::query()->find($this->event->stage->plan?->conversation?->user_id));
    }

    /** El id que conoce el frontend: el del plan propuesto, aunque haya otro con el mismo nombre. */
    private function planId(): ?int
    {
        $plan = $this->event->stage->plan;

        return once(fn () => PlanProposal::query()
            ->where('conversacion_id', $plan->conversacion_id)
            ->where('pipeline_id', $plan->pipeline_id)
            ->latest('id')
            ->get()
            ->first(fn (PlanProposal $proposal) => hash_equals($plan->huella, PlanRegistry::fingerprint($proposal->plan)))
            ?->id);
    }
}
