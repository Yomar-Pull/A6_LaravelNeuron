<?php

namespace App\Services\Plans;

use App\Events\PlanActivity;
use App\Http\Resources\Frontend\PlanEventResource;
use App\Models\Conversation;
use App\Models\ExecutionStage;
use App\Models\PlanProposal;
use App\Models\StageEvent;
use App\Models\User;
use App\Services\Agent\KeySwitchChunk;
use App\Services\Agent\ThinkingTags;
use Generator;
use NeuronAI\Chat\Messages\Stream\Chunks\ReasoningChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\ToolResultChunk;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Tools\ToolOutput;

/**
 * Guarda lo que pasa en una etapa y avisa a su dueño. El texto del modelo llega en trozos muy chicos:
 * se juntan hasta medio segundo, para no escribir una fila por palabra. De una herramienta se guarda
 * qué pidió y si se pudo, nunca su salida.
 */
final class StageActivity
{
    private const FLUSH_SECONDS = 0.5;

    private string $kind = '';

    private string $text = '';

    private float $since = 0;

    /**
     * Recorre la ejecución de una etapa guardando lo que ocurre; devuelve su estado final. Si falla,
     * lo que alcanzó a decir también queda guardado.
     *
     * @template TState
     *
     * @param  Generator<int, object, mixed, TState>  $events
     * @return TState
     */
    public function follow(ExecutionStage $stage, Generator $events): mixed
    {
        $tags = new ThinkingTags;
        try {
            foreach ($events as $event) {
                match (true) {
                    $event instanceof ReasoningChunk => $this->append($stage, 'thinking', $event->content),
                    $event instanceof TextChunk => $this->appendAll($stage, $tags->feed($event->content)),
                    $event instanceof ToolResultChunk => $this->tool($stage, $event->tool),
                    $event instanceof KeySwitchChunk => $this->record($stage, 'key_switch'),
                    default => null,
                };
            }
            $this->appendAll($stage, $tags->flush());

            return $events->getReturn();
        } finally {
            $this->flush($stage);
        }
    }

    /** @param  array<string, mixed>|null  $detail */
    public function record(ExecutionStage $stage, string $type, ?array $detail = null, ?string $tool = null): void
    {
        $this->flush($stage);
        $this->save($stage, $type, $detail, $tool);
    }

    /** @param  list<array{string, string}>  $pieces */
    private function appendAll(ExecutionStage $stage, array $pieces): void
    {
        foreach ($pieces as [$kind, $text]) {
            $this->append($stage, $kind === 'delta' ? 'message' : $kind, $text);
        }
    }

    private function append(ExecutionStage $stage, string $kind, string $text): void
    {
        if ($kind !== $this->kind) {
            $this->flush($stage);
            $this->kind = $kind;
            $this->since = microtime(true);
        }
        $this->text .= $text;
        if (microtime(true) - $this->since >= self::FLUSH_SECONDS) {
            $this->flush($stage);
        }
    }

    private function flush(ExecutionStage $stage): void
    {
        if ($this->text !== '') {
            $this->save($stage, $this->kind, ['text' => $this->text]);
        }
        [$this->kind, $this->text] = ['', ''];
    }

    private function tool(ExecutionStage $stage, ToolCall $call): void
    {
        $result = $call->getResult();
        $failed = $result instanceof ToolOutput && $result->isError();
        $inputs = $call->getInputs();
        $request = implode(' ', array_filter([$inputs['comando'] ?? '', ...(array) ($inputs['argumentos'] ?? []), $inputs['texto'] ?? '', $inputs['ruta'] ?? ''], fn (mixed $part) => is_string($part) && $part !== ''));
        $detail = ['message' => mb_substr($request, 0, 300), 'ok' => ! $failed];
        if ($failed) {
            $error = json_decode((string) $result, true)['error'] ?? null;
            $detail['error'] = isset($error['code']) ? "{$error['code']}: {$error['message']}" : mb_substr((string) $result, 0, 300);
        }
        $this->record($stage, 'tool', $detail, $call->getName());
    }

    /** @param  array<string, mixed>|null  $detail */
    private function save(ExecutionStage $stage, string $type, ?array $detail, ?string $tool = null): void
    {
        $event = new StageEvent([
            'plan_id' => $stage->plan_id,
            'etapa_ejecucion_id' => $stage->id,
            'intento' => $stage->intentos,
            'tipo' => $type,
            'herramienta' => $tool,
            'detalle' => $detail,
        ]);
        $event->tenant_id = $stage->tenant_id;
        $event->save();
        $event->setRelation('stage', $stage);
        $this->notify($stage, $event);
    }

    private function notify(ExecutionStage $stage, StageEvent $event): void
    {
        $plan = $stage->plan;
        $planId = PlanProposal::query()
            ->where('conversacion_id', $plan->conversacion_id)
            ->where('pipeline_id', $plan->pipeline_id)
            ->latest('id')
            ->value('id');
        $owner = User::query()->find(Conversation::query()->whereKey($plan->conversacion_id)->value('user_id'));
        if ($planId !== null && $owner !== null) {
            PlanActivity::dispatch($owner, $planId, (new PlanEventResource($event))->resolve());
        }
    }
}
