<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Services\Agent\ConversationTurn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * El usuario aprueba o rechaza lo que el agente dejó pendiente (un plan) y el turno en pausa continúa
 * desde donde quedó. Responde como un mensaje: la respuesta del agente, el historial y lo que siga
 * pendiente. Si no hay nada pendiente, 409 (bootstrap/app.php).
 */
class ConversationApprovalController extends Controller
{
    public function __invoke(Request $request, Conversation $conversation, ConversationTurn $turn): JsonResponse
    {
        $validated = $request->validate([
            'decisiones' => ['required', 'array', 'min:1', 'max:32'],
            'decisiones.*.id' => ['required', 'string', 'max:255', 'distinct'],
            'decisiones.*.decision' => ['required', Rule::in(['aprobar', 'rechazar'])],
            'decisiones.*.motivo' => ['nullable', 'string', 'max:2000'],
        ]);

        return ConversationMessageController::respond($conversation, $turn->decide($conversation, $validated['decisiones']));
    }
}
