<?php

use App\Http\Controllers\Api\AiKeyController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\ConversationApprovalController;
use App\Http\Controllers\Api\ConversationController;
use App\Http\Controllers\Api\ConversationMessageController;
use App\Http\Controllers\Api\ConversationPlanController;
use App\Http\Controllers\Frontend\ApiKeyController as FrontendApiKeyController;
use App\Http\Controllers\Frontend\AuthController as FrontendAuthController;
use App\Http\Controllers\Frontend\ChatController as FrontendChatController;
use App\Http\Controllers\Frontend\ConversationController as FrontendConversationController;
use App\Http\Controllers\Frontend\GithubController as FrontendGithubController;
use App\Http\Controllers\Frontend\MemoryController as FrontendMemoryController;
use App\Http\Controllers\Frontend\PlanController as FrontendPlanController;
use App\Http\Controllers\Frontend\ProviderController as FrontendProviderController;
use App\Http\Controllers\Frontend\StatusController as FrontendStatusController;
use Illuminate\Support\Facades\Route;

/*
 * Contrato del frontend compartido con A5 (docs/api.md de ese repo): el mismo frontend habla con las
 * dos alternativas. El tenant viaja en el header `X-Tenant` y los errores tienen el formato
 * `{"error": {"code", "message"}}` (FrontendError). Usa los mismos servicios que /api/v1.
 */
Route::middleware('tenant.header')->name('frontend.')->group(function () {
    Route::get('/status', FrontendStatusController::class)->name('status');
    Route::post('/auth/login', [FrontendAuthController::class, 'login'])->middleware('throttle:login')->name('auth.login');

    Route::middleware('auth:api')->group(function () {
        Route::post('/auth/logout', [FrontendAuthController::class, 'logout'])->name('auth.logout');
        Route::get('/me', [FrontendAuthController::class, 'me'])->name('me');
        Route::get('/providers', FrontendProviderController::class)->name('providers');
        Route::get('/me/api-keys', [FrontendApiKeyController::class, 'index'])->name('me.api-keys.index');
        Route::post('/me/api-keys', [FrontendApiKeyController::class, 'store'])->name('me.api-keys.store');
        Route::patch('/me/api-keys/{apiKey}', [FrontendApiKeyController::class, 'update'])
            ->whereNumber('apiKey')->can('manage', 'apiKey')->name('me.api-keys.update');
        Route::delete('/me/api-keys/{apiKey}', [FrontendApiKeyController::class, 'destroy'])
            ->whereNumber('apiKey')->can('manage', 'apiKey')->name('me.api-keys.destroy');
        Route::get('/me/memories', [FrontendMemoryController::class, 'index'])->name('memories.index');
        Route::delete('/me/memories/{memory}', [FrontendMemoryController::class, 'destroy'])
            ->whereNumber('memory')
            ->can('delete', 'memory')
            ->name('memories.destroy');
        // GitHub: A6 no lo tiene; responde lo que hay (ver su controlador).
        Route::get('/me/github', [FrontendGithubController::class, 'show'])->name('me.github.show');
        Route::post('/me/github/connect', [FrontendGithubController::class, 'connect'])->name('me.github.connect');
        Route::delete('/me/github', [FrontendGithubController::class, 'destroy'])->name('me.github.destroy');
        Route::post('/chat', FrontendChatController::class)->middleware('throttle:chat')->name('chat');
        Route::post('/conversations/{conversation}/stop', [FrontendChatController::class, 'stop'])
            ->can('view', 'conversation')->name('conversations.stop');
        Route::get('/conversations', [FrontendConversationController::class, 'index'])->name('conversations.index');
        Route::get('/conversations/{conversation}/messages', [FrontendConversationController::class, 'messages'])
            ->can('view', 'conversation')
            ->name('conversations.messages');
        Route::delete('/conversations/{conversation}', [FrontendConversationController::class, 'destroy'])
            ->can('view', 'conversation')
            ->name('conversations.destroy');

        Route::get('/conversations/{conversation}/plans', [FrontendPlanController::class, 'forConversation'])
            ->can('view', 'conversation')
            ->name('conversations.plans');
        Route::get('/plans/{plan}', [FrontendPlanController::class, 'show'])->whereNumber('plan')->can('view', 'plan')->name('plans.show');
        Route::get('/plans/{plan}/events', [FrontendPlanController::class, 'events'])->whereNumber('plan')->can('view', 'plan')->name('plans.events');
        Route::post('/plans/{plan}/approve', [FrontendPlanController::class, 'approve'])->whereNumber('plan')->can('view', 'plan')->name('plans.approve');
        Route::post('/plans/{plan}/reject', [FrontendPlanController::class, 'reject'])->whereNumber('plan')->can('view', 'plan')->name('plans.reject');
    });
});

Route::prefix('v1')->group(function () {
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');

    Route::middleware('auth:api')->group(function () {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);

        // Todo lo que pertenece a un tenant cuelga de su slug; solo entran sus usuarios activos.
        Route::prefix('/tenants/{tenant}')->middleware('tenant.member')->group(function () {
            Route::apiResource('conversaciones', ConversationController::class)
                ->parameters(['conversaciones' => 'conversation'])
                ->only(['index', 'store', 'show'])
                ->middlewareFor('show', 'can:view,conversation');
            Route::post('/conversaciones/{conversation}/mensajes', ConversationMessageController::class)
                ->can('sendMessage', 'conversation');
            Route::post('/conversaciones/{conversation}/aprobaciones', ConversationApprovalController::class)
                ->can('sendMessage', 'conversation');
            Route::get('/conversaciones/{conversation}/planes', ConversationPlanController::class)
                ->can('view', 'conversation');
            Route::get('/catalogo', CatalogController::class);
            Route::get('/clave-ia', [AiKeyController::class, 'show']);
            Route::put('/clave-ia', [AiKeyController::class, 'update']);
            Route::delete('/clave-ia', [AiKeyController::class, 'destroy']);
        });
    });
});
