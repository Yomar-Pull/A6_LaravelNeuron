<?php

use App\Http\ApiError;
use App\Http\Middleware\EnsureActiveAccount;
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
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Stancl\Tenancy\Contracts\TenantCouldNotBeIdentifiedException;
use Stancl\Tenancy\Middleware\InitializeTenancyByRequestData;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Autorización de los canales privados: POST /api/broadcasting/auth con X-Tenant y el token de la API.
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['prefix' => 'api', 'middleware' => ['api', InitializeTenancyByRequestData::class, 'auth:api']])
    ->withMiddleware(function (Middleware $middleware): void {
        // Laravel no tiene página de login: a un invitado se le responde 401, no se le redirige.
        $middleware->redirectGuestsTo(fn () => null);
        $middleware->alias(['account.active' => EnsureActiveAccount::class]);
        // Una cuenta suspendida recibe 403 antes de buscar {conversation} y demás modelos de la ruta.
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureActiveAccount::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // La API responde siempre JSON (errores de validación, 401, 404…), aunque el cliente no envíe
        // `Accept: application/json`: nunca páginas HTML ni redirecciones.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());

        // Los errores de la API, con el formato del contrato del frontend.
        $exceptions->render(fn (Throwable $exception, Request $request) => ApiError::appliesTo($request) ? ApiError::response($exception) : null);

        // Son errores esperados: el usuario los provoca al usar la app y ya recibe su respuesta (ApiError).
        // El de AgentTurnFailed ya lo reportó ConversationTurn con su causa.
        $exceptions->dontReport([
            TenantCouldNotBeIdentifiedException::class,
            AgentTurnFailed::class,
            AgentLimitReached::class,
            MissingAiKey::class,
            ConversationBusyException::class,
            ConversationAwaitingApproval::class,
            NothingToResume::class,
            NoPendingApproval::class,
            TurnStopped::class,
            PlanNotPending::class,
            PlanNotRunning::class,
            PlanNotApprovable::class,
        ]);
    })->create();
