<?php

use App\Http\FrontendError;
use App\Http\Middleware\EnsureTenantFromHeader;
use App\Http\Middleware\EnsureTenantMember;
use App\Services\Agent\AgentLimitReached;
use App\Services\Agent\AgentTurnFailed;
use App\Services\Agent\ConversationAwaitingApproval;
use App\Services\Agent\ConversationBusyException;
use App\Services\Agent\MissingAiKey;
use App\Services\Agent\NoPendingApproval;
use App\Tenancy\TenantNotFound;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Autorización de los canales privados: POST /api/broadcasting/auth con el token de la API.
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['prefix' => 'api', 'middleware' => ['auth:api']])
    ->withMiddleware(function (Middleware $middleware): void {
        // Laravel no tiene página de login: a un invitado se le responde 401, no se le redirige.
        $middleware->redirectGuestsTo(fn () => null);
        $middleware->alias(['tenant.member' => EnsureTenantMember::class, 'tenant.header' => EnsureTenantFromHeader::class]);
        // El tenant se fija antes de resolver {conversation} y demás modelos de la ruta.
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureTenantMember::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureTenantFromHeader::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // La API responde siempre JSON (errores de validación, 401, 404…), aunque el cliente no envíe
        // `Accept: application/json`: nunca páginas HTML ni redirecciones.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());

        // Las rutas del frontend responden con el formato de su contrato; va primero para ganarle a los
        // de abajo, que son los de /api/v1.
        $exceptions->dontReport(TenantNotFound::class);
        $exceptions->render(fn (Throwable $exception, Request $request) => FrontendError::appliesTo($request) ? FrontendError::response($exception) : null);

        // ConversationTurn reporta al log la excepción original de NeuronAI (con su detalle); aquí no se
        // reporta otra vez y al cliente solo le llega el motivo.
        $exceptions->dontReport(AgentTurnFailed::class);
        $exceptions->render(fn (AgentTurnFailed $exception) => response()->json(['message' => $exception->getMessage()], 502));
        $exceptions->dontReport(AgentLimitReached::class);
        $exceptions->render(fn (AgentLimitReached $exception) => response()->json(['message' => $exception->getMessage()], 422));
        $exceptions->dontReport(MissingAiKey::class);
        $exceptions->render(fn (MissingAiKey $exception) => response()->json(['message' => $exception->getMessage()], 422));
        $exceptions->render(fn (ConversationBusyException $exception) => response()->json(['message' => $exception->getMessage()], 409));
        $exceptions->render(fn (ConversationAwaitingApproval $exception) => response()->json(['message' => $exception->getMessage()], 409));
        $exceptions->render(fn (NoPendingApproval $exception) => response()->json(['message' => $exception->getMessage()], 409));
    })->create();
