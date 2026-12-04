<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ConversationResource;
use App\Models\AgentMessage;
use App\Models\Conversation;
use App\Models\PlanProposal;
use App\Neuron\ConversationRemoval;
use App\Neuron\UnfinishedTurn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use NeuronAI\Chat\History\EloquentMessageStore;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Tools\ToolCall;

/**
 * El historial del frontend: las conversaciones del usuario en el tenant de `X-Tenant`. Las de otro
 * miembro no existen para él (ConversationPolicy responde 404).
 */
class ConversationController extends Controller
{
    /** El encabezado con que Summarization de NeuronAI guarda el resumen, como un mensaje del usuario. */
    private const SUMMARY = "## Previous conversation summary:\n\n";

    public function index(Request $request): AnonymousResourceCollection
    {
        $pageSize = Number::clamp($request->integer('pageSize', 30), 1, 100);

        return ConversationResource::collection(
            $request->user()->conversations()->orderByDesc('updated_at')->orderByDesc('id')->paginate($pageSize)
        );
    }

    /**
     * Lo que se ve en el chat: los mensajes del usuario y el texto del agente, en orden. De las
     * herramientas solo se ven los planes propuestos y lo que el usuario respondió al descartarlos. Una
     * respuesta que quedó a medias va al final como `FAILED`: se continúa con `resume`. Si la conversación
     * se resumió, empieza con el resumen como un aviso (`role: summary`): los mensajes resumidos ya no existen.
     */
    public function messages(Conversation $conversation): JsonResponse
    {
        $createdAt = AgentMessage::query()->where('thread_id', $conversation->id)->pluck('created_at', 'message_id');
        $plans = PlanProposal::query()->where('conversacion_id', $conversation->id)->get()->keyBy('accion_id');
        $visible = [];
        foreach ((new EloquentMessageStore(AgentMessage::class))->loadAll($conversation->id) as $message) {
            $content = self::content($message, $plans);
            if ($content === null) {
                continue;
            }
            // Un plan se fecha con su propuesta: así el frontend pone su tarjeta en este mensaje.
            $plan = $message instanceof ToolCallMessage ? self::plans($message, $plans)->first() : null;
            $visible[] = [
                'id' => $message->getId(),
                'role' => match (true) {
                    self::isSummary($message) => 'summary',
                    $message instanceof UserMessage => 'user',
                    default => 'assistant',
                },
                'content' => $content,
                'status' => 'COMPLETED',
                'createdAt' => ($plan->created_at ?? $createdAt->get($message->getId()))?->toIso8601String(),
            ];
        }

        return response()->json(['data' => [...$visible, ...self::unfinished($conversation, array_column($visible, 'id'))]]);
    }

    /**
     * @param  list<string>  $shown  los mensajes que ya se ven
     * @return list<array{id: string, role: string, content: ?string, status: string, createdAt: null}>
     */
    private static function unfinished(Conversation $conversation, array $shown): array
    {
        $run = UnfinishedTurn::of($conversation);
        if ($run === null) {
            return [];
        }
        $messages = [];
        foreach (UnfinishedTurn::question($run) as $question) {
            if (! in_array($question->getId(), $shown, true)) {
                $messages[] = ['id' => $question->getId(), 'role' => 'user', 'content' => $question->getContent(), 'status' => 'COMPLETED', 'createdAt' => null];
            }
        }

        return [...$messages, ['id' => $run->runId, 'role' => 'assistant', 'content' => '', 'status' => 'FAILED', 'createdAt' => null]];
    }

    /** @param  Collection<string, PlanProposal>  $plans  por id de la llamada */
    private static function content(Message $message, Collection $plans): ?string
    {
        return match (true) {
            self::isSummary($message) => Str::after($message->getContent(), self::SUMMARY),
            $message instanceof ToolResultMessage => self::text(collect($message->getToolCalls())->map->getRejectReason()->unique()),
            $message instanceof ToolCallMessage => self::text(self::plans($message, $plans)->map->text()->prepend($message->getContent())),
            $message instanceof UserMessage, $message instanceof AssistantMessage => $message->getContent(),
            default => null,
        };
    }

    private static function isSummary(Message $message): bool
    {
        return $message instanceof UserMessage && str_starts_with((string) $message->getContent(), self::SUMMARY);
    }

    /** @return Collection<int, PlanProposal> los planes propuestos en ese mensaje */
    private static function plans(ToolCallMessage $message, Collection $plans): Collection
    {
        return collect($message->getToolCalls())->map(fn (ToolCall $call) => $plans->get($call->getCallId()))->filter()->values();
    }

    /** @param  Collection<int, ?string>  $parts */
    private static function text(Collection $parts): ?string
    {
        return $parts->filter()->implode("\n\n") ?: null;
    }

    /** Borra la conversación y su historial; si está trabajando, primero la detiene. */
    public function destroy(Conversation $conversation, ConversationRemoval $removal): Response
    {
        $removal->remove($conversation);

        return response()->noContent();
    }
}
