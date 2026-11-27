<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Services\Agent\ConversationTurn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Envía un mensaje al agente dentro de una conversación del usuario y devuelve la respuesta con el
 * historial completo. Si el agente falla se responde 502, y si la conversación todavía está
 * respondiendo otro mensaje, 409 (bootstrap/app.php).
 */
class ConversationMessageController extends Controller
{
    public function __invoke(Request $request, Conversation $conversation, ConversationTurn $turn): JsonResponse
    {
        $validated = $request->validate([
            'mensaje' => ['required', 'string', 'max:20000'],
        ]);

        $result = $turn->send($conversation, $validated['mensaje']);

        return response()->json([
            'conversacionId' => $conversation->id,
            'respuesta' => $result->answer,
            'mensajes' => $result->messages,
        ]);
    }
}
