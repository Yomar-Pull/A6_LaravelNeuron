<?php

namespace App\Events;

use App\Broadcasting\UserChannel;
use App\Models\User;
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

    /** @param  array<string, mixed>  $event */
    public function __construct(public readonly User $owner, public readonly int $planId, public readonly array $event) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel(UserChannel::name($this->owner))];
    }

    public function broadcastAs(): string
    {
        return 'plan.activity';
    }

    /** @return array{planId: int, event: array<string, mixed>} */
    public function broadcastWith(): array
    {
        return ['planId' => $this->planId, 'event' => $this->event];
    }

    /** Sin un servidor de WebSockets no hay a quién avisar, y el driver `log` copiaría todo al log. */
    public function broadcastWhen(): bool
    {
        return ! in_array(config('broadcasting.default'), ['log', 'null', null], true);
    }
}
