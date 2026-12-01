<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Http\Resources\Frontend\ConversationResource;
use App\Models\AgentMessage;
use App\Models\Conversation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use NeuronAI\Chat\History\EloquentMessageStore;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Chat\Messages\UserMessage;

/**
 * El historial del frontend: las conversaciones del usuario en el tenant de `X-Tenant`. Las de otro
 * miembro no existen para él (ConversationPolicy responde 404).
 */
class ConversationController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $pageSize = min(max((int) $request->query('pageSize', 30), 1), 100);

        return ConversationResource::collection(
            $request->user()->conversations()->orderByDesc('updated_at')->orderByDesc('id')->paginate($pageSize)
        );
    }

    /**
     * Lo que se ve en el chat: los mensajes del usuario y el texto del agente, en orden. Se omiten las
     * llamadas a herramientas y sus resultados, que el frontend no muestra.
     */
    public function messages(Conversation $conversation): JsonResponse
    {
        $createdAt = AgentMessage::query()->where('thread_id', $conversation->id)->pluck('created_at', 'message_id');
        $visible = array_filter(
            (new EloquentMessageStore(AgentMessage::class))->loadAll($conversation->id),
            fn (Message $message) => ! $message instanceof ToolResultMessage
                && ($message instanceof UserMessage || $message instanceof AssistantMessage)
                && $message->getContent() !== null,
        );

        return response()->json(['data' => array_values(array_map(fn (Message $message) => [
            'id' => $message->getId(),
            'role' => $message instanceof UserMessage ? 'user' : 'assistant',
            'content' => $message->getContent(),
            'status' => 'COMPLETED',
            'createdAt' => $createdAt->get($message->getId())?->toIso8601String(),
        ], $visible))]);
    }

    /** Borra la conversación y su historial (ConversationObserver). */
    public function destroy(Conversation $conversation): Response
    {
        $conversation->delete();

        return response()->noContent();
    }
}
