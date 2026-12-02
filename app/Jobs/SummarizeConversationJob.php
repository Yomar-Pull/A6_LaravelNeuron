<?php

namespace App\Jobs;

use App\Models\Conversation;
use App\Services\Agent\MissingAiKey;
use App\Services\Agent\SummaryAgent;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Pone al día el resumen de una conversación larga. Una conversación se resume en un solo job a la vez,
 * y cada parte queda guardada: repetirlo no repite lo hecho. stancl restaura la empresa que lo encoló.
 */
class SummarizeConversationJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout;

    /** Si el worker muere, la conversación no queda sin resumen para siempre. */
    public int $uniqueFor;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public string $conversationId)
    {
        // Menor que el `retry_after` de la cola, como en RunStageJob.
        $this->timeout = (int) config('agent.lease_seconds');
        $this->uniqueFor = $this->timeout * $this->tries;
    }

    public function uniqueId(): string
    {
        return $this->conversationId;
    }

    /** @return list<string> */
    public function tags(): array
    {
        return ['tenant:'.tenant('id'), "conversacion:{$this->conversationId}"];
    }

    public function handle(SummaryAgent $agent): void
    {
        $conversation = Conversation::query()->find($this->conversationId);
        try {
            // Un usuario suspendido no sigue gastando su clave; se revisa antes de cada llamada.
            while ($conversation?->user()->first()?->isActive() && $agent->advance($conversation)) {
                $conversation = $conversation->fresh();
            }
        } catch (MissingAiKey) {
            // Sin clave no hay resumen; el chat tampoco podría seguir.
        }
    }
}
