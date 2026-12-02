<?php

use App\Http\Controllers\Api\AiKeyController;
use App\Http\Controllers\Api\ApiKeyController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\ConversationController;
use App\Http\Controllers\Api\GithubController;
use App\Http\Controllers\Api\MemoryController;
use App\Http\Controllers\Api\PlanController;
use App\Http\Controllers\Api\ProviderController;
use App\Http\Controllers\Api\StatusController;
use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyByRequestData;

/*
 * Contrato del frontend compartido con A5 (docs/api.md de ese repo): el mismo frontend habla con las
 * dos alternativas. La empresa viaja en el header `X-Tenant` y stancl abre su base. Los errores tienen el formato
 * `{"error": {"code", "message"}}` (ApiError).
 */
Route::middleware(InitializeTenancyByRequestData::class)->name('api.')->group(function () {
    Route::get('/status', StatusController::class)->name('status');
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login')->name('auth.login');

    Route::middleware(['auth:api', 'account.active'])->group(function () {
        Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
        Route::get('/me', [AuthController::class, 'me'])->name('me');
        Route::get('/me/catalog', CatalogController::class)->name('catalog');
        Route::get('/me/ai-key', [AiKeyController::class, 'show'])->name('ai-key.show');
        Route::put('/me/ai-key', [AiKeyController::class, 'update'])->name('ai-key.update');
        Route::delete('/me/ai-key', [AiKeyController::class, 'destroy'])->name('ai-key.destroy');
        Route::get('/providers', ProviderController::class)->name('providers');
        Route::get('/me/api-keys', [ApiKeyController::class, 'index'])->name('me.api-keys.index');
        Route::post('/me/api-keys', [ApiKeyController::class, 'store'])->name('me.api-keys.store');
        Route::patch('/me/api-keys/{apiKey}', [ApiKeyController::class, 'update'])
            ->whereNumber('apiKey')->can('manage', 'apiKey')->name('me.api-keys.update');
        Route::delete('/me/api-keys/{apiKey}', [ApiKeyController::class, 'destroy'])
            ->whereNumber('apiKey')->can('manage', 'apiKey')->name('me.api-keys.destroy');
        // GitHub: A6 no lo tiene; responde lo que hay (ver su controlador).
        Route::get('/me/github', [GithubController::class, 'show'])->name('me.github.show');
        Route::post('/me/github/connect', [GithubController::class, 'connect'])->name('me.github.connect');
        Route::delete('/me/github', [GithubController::class, 'destroy'])->name('me.github.destroy');
        Route::get('/me/memories', [MemoryController::class, 'index'])->name('memories.index');
        Route::delete('/me/memories/{memory}', [MemoryController::class, 'destroy'])
            ->whereNumber('memory')
            ->can('delete', 'memory')
            ->name('memories.destroy');
        Route::post('/chat', ChatController::class)->middleware('throttle:chat')->name('chat');
        Route::post('/conversations/{conversation}/stop', [ChatController::class, 'stop'])
            ->can('view', 'conversation')->name('conversations.stop');
        Route::post('/conversations/{conversation}/resume', [ChatController::class, 'resume'])
            ->middleware('throttle:chat')->can('sendMessage', 'conversation')->name('conversations.resume');
        Route::get('/conversations', [ConversationController::class, 'index'])->name('conversations.index');
        Route::get('/conversations/{conversation}/messages', [ConversationController::class, 'messages'])
            ->can('view', 'conversation')
            ->name('conversations.messages');
        Route::delete('/conversations/{conversation}', [ConversationController::class, 'destroy'])
            ->can('view', 'conversation')
            ->name('conversations.destroy');

        Route::get('/conversations/{conversation}/plans', [PlanController::class, 'forConversation'])
            ->can('view', 'conversation')
            ->name('conversations.plans');
        Route::get('/plans/{plan}', [PlanController::class, 'show'])->whereNumber('plan')->can('view', 'plan')->name('plans.show');
        Route::get('/plans/{plan}/events', [PlanController::class, 'events'])->whereNumber('plan')->can('view', 'plan')->name('plans.events');
        Route::post('/plans/{plan}/approve', [PlanController::class, 'approve'])->whereNumber('plan')->can('view', 'plan')->name('plans.approve');
        Route::post('/plans/{plan}/reject', [PlanController::class, 'reject'])->whereNumber('plan')->can('view', 'plan')->name('plans.reject');
        Route::post('/plans/{plan}/cancel', [PlanController::class, 'cancel'])->whereNumber('plan')->can('view', 'plan')->name('plans.cancel');
    });
});
