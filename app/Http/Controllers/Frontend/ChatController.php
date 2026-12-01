<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Http\FrontendError;
use App\Models\Conversation;
use App\Services\Agent\AgentTurnFailed;
use App\Services\Agent\ConversationTurn;
use App\Services\Agent\TurnResult;
use Generator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * POST /api/chat del contrato del frontend: el mensaje va al agente orquestador y la respuesta llega
 * en server-sent events mientras el modelo la escribe.
 *
 * | Evento     | Datos              |                                                              |
 * |------------|--------------------|--------------------------------------------------------------|
 * | `delta`  | `text`             | un trozo de la respuesta, en orden                                  |
 * | `plan`   | `id`               | el agente propuso un plan: se pide con GET /api/plans/{id} y se    |
 * |          |                    | aprueba o rechaza; hasta entonces la conversación espera           |
 * | `done`   | `conversationId`,  | terminó y quedó guardada; se envía ese id en el siguiente mensaje. |
 * |          | `model`, `fallback`| el modelo que respondió y si fue una clave de respaldo            |
 * | `error`  | `code`, `message`  | falló después de empezar el stream                                 |
 *
 * Lo que falla antes de empezar (validación, conversación ajena, sin clave de IA, conversación
 * ocupada o en espera de una decisión) es un error JSON normal (FrontendError).
 */
class ChatController extends Controller
{
    public function __invoke(Request $request, ConversationTurn $turn): StreamedResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:20000'],
            'conversationId' => ['nullable', 'string', 'max:64'],
        ]);

        $conversation = $this->conversation($request, $validated['conversationId'] ?? null, $validated['message']);
        try {
            $answer = $turn->stream($conversation, $validated['message']);
        } catch (Throwable $exception) {
            // Una conversación nueva que no llegó a empezar no queda vacía en el historial.
            if ($conversation->wasRecentlyCreated) {
                $conversation->delete();
            }
            throw $exception;
        }

        return response()->stream(fn () => $this->send($answer, $conversation), headers: [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /** La conversación del usuario que se continúa, o una nueva titulada con el primer mensaje. */
    private function conversation(Request $request, ?string $id, string $message): Conversation
    {
        if ($id !== null) {
            $conversation = Conversation::query()->findOrFail($id);
            Gate::authorize('sendMessage', $conversation);

            return $conversation;
        }

        $conversation = new Conversation(['titulo' => Str::limit(Str::squish($message), 60)]);
        $conversation->user()->associate($request->user());
        $conversation->save();

        return $conversation;
    }

    /**
     * Si el usuario cierra la pestaña o detiene la respuesta, el turno sigue hasta el final y queda
     * guardado: cortarlo a mitad dejaría la ejecución de NeuronAI tomada y la conversación ocupada.
     *
     * @param  Generator<int, string, mixed, TurnResult>  $answer
     */
    private function send(Generator $answer, Conversation $conversation): void
    {
        ignore_user_abort(true);
        try {
            foreach ($answer as $text) {
                self::event('delta', ['text' => $text]);
            }
            $result = $answer->getReturn();
            foreach ($result->pendingApprovals as $approval) {
                if ($approval['planId'] !== null) {
                    self::event('plan', ['id' => $approval['planId']]);
                }
            }
            // `model` y `fallback` se agregan al contrato de A5: qué modelo respondió y si fue una clave de
            // respaldo porque la primera falló.
            self::event('done', ['conversationId' => $conversation->id, 'model' => $result->model, 'fallback' => $result->fromBackup]);
        } catch (Throwable $exception) {
            // AgentTurnFailed ya se reportó con su causa; cualquier otro error es nuestro.
            if (! $exception instanceof AgentTurnFailed) {
                report($exception);
            }
            self::event('error', FrontendError::describe($exception)['error']);
        }
    }

    /** @param  array<string, mixed>  $data */
    private static function event(string $name, array $data): void
    {
        echo "event: {$name}\ndata: ".json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n\n";
        if (ob_get_level() > 0) {
            ob_flush();
        }
        flush();
    }
}
