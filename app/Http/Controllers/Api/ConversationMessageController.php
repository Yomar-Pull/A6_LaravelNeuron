<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Services\Agent\ConversationTurn;
use App\Services\Agent\TurnResult;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Envía un mensaje al agente dentro de una conversación del usuario y devuelve la respuesta con el
 * historial completo y lo que haya quedado pendiente de aprobación. Si el agente falla se responde
 * 502; si la conversación todavía responde otro mensaje o espera una decisión, 409 (bootstrap/app.php).
 */
class ConversationMessageController extends Controller
{
    public function __invoke(Request $request, Conversation $conversation, ConversationTurn $turn): JsonResponse
    {
        $validated = $request->validate([
            'mensaje' => ['required', 'string', 'max:20000'],
        ]);

        return self::respond($conversation, $turn->send($conversation, $validated['mensaje']));
    }
    public static function respond(Conversation $conversation, TurnResult $result): JsonResponse
    {
        return response()->json([
            'conversacionId' => $conversation->id,
            'respuesta' => $result->answer,
            'mensajes' => $result->messages,
            'aprobacionesPendientes' => $result->pendingApprovals,
        ]);
    }
}
