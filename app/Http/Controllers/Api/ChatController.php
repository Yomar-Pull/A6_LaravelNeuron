<?php

namespace App\Http\Controllers\Api;

use App\Http\ApiError;
use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Services\Agent\AgentLimitReached;
use App\Services\Agent\AgentTurnFailed;
use App\Services\Agent\ConversationTurn;
use App\Services\Agent\TurnResult;
use App\Services\Agent\TurnStopped;
use App\Services\Agent\TurnStops;
use Generator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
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
 * | `delta`  | `text`             | un trozo de la respuesta, en orden; un plan propuesto va entero    |
 * | `start`  | `conversationId`   | empezó; con ese id se puede detener                                |
 * | `thinking` | `text`           | un trozo de lo que piensa el modelo, si lo comparte                |
 * | `step`   | `type`, `reason`   | `key_switch`: una clave falló y se usa otra; `plan_rejected`        |
 * | `plan`   | `id`               | el agente propuso un plan: se pide con GET /api/plans/{id} y se    |
 * |          |                    | aprueba o rechaza; otro mensaje lo descarta y pide replantearlo    |
 * | `done`   | `conversationId`,  | terminó y quedó guardada; se envía ese id en el siguiente mensaje. |
 * |          | `model`, `fallback`| el modelo que respondió y si fue una clave de respaldo            |
 * | `error`  | `code`, `message`, | falló después de empezar el stream; el siguiente mensaje sigue en  |
 * |          | `conversationId`   | esa conversación                                                   |
 *
 * Lo que falla antes de empezar (validación, conversación ajena, sin clave de IA, conversación
 * ocupada) es un error JSON normal (ApiError).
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

        return $this->respond($answer, $conversation);
    }

    /**
     * Continúa la respuesta que cortó un error, con los mismos eventos. El texto que se alcanzó a ver
     * llega otra vez, entero: el cliente descarta el anterior.
     */
    public function resume(Conversation $conversation, ConversationTurn $turn): StreamedResponse
    {
        return $this->respond($turn->resume($conversation), $conversation);
    }

    /** Detiene la respuesta en curso; si no hay ninguna, no hace nada (el turno siguiente lo olvida). */
    public function stop(Conversation $conversation): Response
    {
        TurnStops::request($conversation->id);

        return response()->noContent();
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

    /** @param  Generator<int, array{string, array<string, mixed>}, mixed, TurnResult>  $answer */
    private function respond(Generator $answer, Conversation $conversation): StreamedResponse
    {
        return response()->stream(fn () => $this->send($answer, $conversation), headers: [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * Si el usuario cierra la pestaña, el turno sigue hasta el final y queda
     * guardado: cortarlo a mitad dejaría la ejecución de NeuronAI tomada y la conversación ocupada.
     *
     * @param  Generator<int, array{string, array<string, mixed>}, mixed, TurnResult>  $answer
     */
    private function send(Generator $answer, Conversation $conversation): void
    {
        ignore_user_abort(true);
        try {
            // El id va primero: con él se puede detener una conversación que recién empieza.
            self::event('start', ['conversationId' => $conversation->id]);
            $hasText = false;
            foreach ($answer as [$name, $data]) {
                $hasText = $hasText || $name === 'delta';
                self::event($name, $data);
            }
            $result = $answer->getReturn();
            foreach ($result->pendingApprovals as $approval) {
                if ($approval['planId'] !== null) {
                    // El plan entero también va en texto: se ve aunque el frontend no tenga tarjetas de plan.
                    self::event('delta', ['text' => ($hasText ? "\n\n" : '').$approval['texto']]);
                    $hasText = true;
                    self::event('plan', ['id' => $approval['planId']]);
                }
            }
            // `model` y `fallback` se agregan al contrato de A5: qué modelo respondió y si fue una clave de
            // respaldo porque la primera falló.
            self::event('done', ['conversationId' => $conversation->id, 'model' => $result->model, 'fallback' => $result->fromBackup]);
        } catch (Throwable $exception) {
            // AgentTurnFailed ya se reportó con su causa; cualquier otro error es nuestro.
            if (! $exception instanceof AgentTurnFailed && ! $exception instanceof TurnStopped && ! $exception instanceof AgentLimitReached) {
                report($exception);
            }
            // Con la conversación, reintentar el mensaje sigue en ella y no abre otra.
            self::event('error', [...ApiError::describe($exception)['error'], 'conversationId' => $conversation->id]);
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
