<?php

use App\Http\ApiError;
use App\Http\Middleware\EnsureActiveAccount;
use App\Permissions\SuspendedSession;
use Illuminate\Auth\AuthenticationException;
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
    // Una cuenta o empresa suspendida recibe 403 ACCOUNT_SUSPENDED y su token se revoca, como en la API.
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['prefix' => 'api', 'middleware' => ['api', InitializeTenancyByRequestData::class, 'auth:api', 'account.active']])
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

        // Una sesión que se cerró al suspender la cuenta o la empresa: 403 ACCOUNT_SUSPENDED, no "tu sesión venció".
        $exceptions->map(fn (AuthenticationException $exception) => app(SuspendedSession::class)->of(request()) ?? $exception);

        // Los errores de la API, con el formato del contrato del frontend.
        $exceptions->render(fn (Throwable $exception, Request $request) => ApiError::appliesTo($request) ? ApiError::response($exception) : null);

        // Los errores esperados de la app (ExpectedError) no se reportan: lo dicen ellos mismos.
        $exceptions->dontReport([TenantCouldNotBeIdentifiedException::class]);
    })->create();
