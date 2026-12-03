<?php

namespace App\Http;

use App\Neuron\Exceptions\AgentLimitReached;
use App\Neuron\Exceptions\AgentTurnFailed;
use App\Neuron\Exceptions\ConversationAwaitingApproval;
use App\Neuron\Exceptions\ConversationBusyException;
use App\Neuron\Exceptions\MissingAiKey;
use App\Neuron\Exceptions\NoPendingApproval;
use App\Neuron\Exceptions\NothingToResume;
use App\Neuron\Exceptions\TurnStopped;
use App\Plans\Exceptions\PlanNotApprovable;
use App\Plans\Exceptions\PlanNotPending;
use App\Plans\Exceptions\PlanNotRunning;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Stancl\Tenancy\Contracts\TenantCouldNotBeIdentifiedException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Los errores de la API con el formato del contrato del frontend (docs/api.md de A5):
 * `{"error": {"code", "message", "details?"}}`. El frontend traduce cada error por su `code`.
 */
final class ApiError
{
    public static function appliesTo(Request $request): bool
    {
        return $request->is('api/*');
    }
    public static function response(Throwable $exception): JsonResponse
    {
        ['status' => $status, 'error' => $error] = self::describe($exception);

        return response()->json(['error' => $error], $status);
    }
    /**
     * El estado HTTP y el cuerpo del error. Lo usa también el chat para los errores que ocurren
     * cuando el stream ya empezó, que llegan como evento `error` con el mismo `code`.
     *
     * @return array{status: int, error: array{code: string, message: string, details?: array<string, mixed>}}
     */
    public static function describe(Throwable $exception): array
    {
        [$status, $code, $message] = match (true) {
            $exception instanceof ValidationException => [422, 'VALIDATION_ERROR', $exception->getMessage()],
            $exception instanceof TenantCouldNotBeIdentifiedException => [404, 'TENANT_NOT_FOUND', 'Esa empresa no existe.'],
            $exception instanceof AuthenticationException => [401, 'UNAUTHENTICATED', 'Tu sesión no es válida o venció.'],
            $exception instanceof MissingAiKey => [422, 'NO_AI_CREDENTIALS', $exception->getMessage()],
            $exception instanceof ConversationBusyException => [409, 'CONVERSATION_BUSY', $exception->getMessage()],
            $exception instanceof ConversationAwaitingApproval => [409, 'AWAITING_APPROVAL', $exception->getMessage()],
            $exception instanceof NoPendingApproval => [409, 'CONFLICT', $exception->getMessage()],
            $exception instanceof NothingToResume => [409, 'NOTHING_TO_RESUME', $exception->getMessage()],
            $exception instanceof AgentLimitReached => [422, $exception->errorCode, $exception->getMessage()],
            $exception instanceof TurnStopped => [409, 'REPLY_STOPPED', $exception->getMessage()],
            $exception instanceof AgentTurnFailed => [502, 'AI_PROVIDER_ERROR', $exception->getMessage()],
            $exception instanceof PlanNotPending => [409, 'PLAN_NOT_PENDING', $exception->getMessage()],
            $exception instanceof PlanNotRunning => [409, 'PLAN_NOT_RUNNING', $exception->getMessage()],
            $exception instanceof PlanNotApprovable => [403, 'PLAN_NOT_APPROVABLE', $exception->getMessage()],
            $exception instanceof HttpExceptionInterface => self::http($exception),
            default => [500, 'SERVER_ERROR', config('app.debug') ? $exception->getMessage() : 'Error interno del servidor.'],
        };

        $error = ['code' => $code, 'message' => $message];
        if ($exception instanceof ValidationException) {
            $error['details'] = $exception->errors();
        } elseif ($exception instanceof PlanNotApprovable) {
            $error['details'] = $exception->details;
        }

        return ['status' => $status, 'error' => $error];
    }
    /** @return array{int, string, string} */
    private static function http(HttpExceptionInterface $exception): array
    {
        $status = $exception->getStatusCode();

        // 404 y 405 con un mensaje fijo: el de Laravel nombra el modelo o la ruta que no se encontró.
        return match ($status) {
            403 => [403, 'FORBIDDEN', $exception->getMessage() ?: 'No tienes permiso para esto.'],
            404 => [404, 'NOT_FOUND', 'El recurso no existe.'],
            405 => [405, 'METHOD_NOT_ALLOWED', 'Método no permitido en esta ruta.'],
            409 => [409, 'CONFLICT', $exception->getMessage() ?: 'El recurso ya existe.'],
            429 => [429, 'TOO_MANY_REQUESTS', 'Demasiados intentos. Inténtalo de nuevo más tarde.'],
            // Una ruta del contrato de A5 que A6 no tiene (GitHub): el mensaje dice por qué.
            501 => [501, 'NOT_IMPLEMENTED', $exception->getMessage() ?: 'No disponible en A6.'],
            default => [$status, $status >= 500 ? 'SERVER_ERROR' : 'HTTP_ERROR', $exception->getMessage() ?: 'Error.'],
        };
    }
}
