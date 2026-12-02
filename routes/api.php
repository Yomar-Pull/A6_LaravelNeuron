<?php

use App\Http\Controllers\Api\AiKeyController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\ConversationController;
use App\Http\Controllers\Api\MemoryController;
use App\Http\Controllers\Api\PlanController;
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
        Route::get('/me/memories', [MemoryController::class, 'index'])->name('memories.index');
        Route::delete('/me/memories/{memory}', [MemoryController::class, 'destroy'])
            ->whereNumber('memory')
            ->can('delete', 'memory')
            ->name('memories.destroy');
        Route::post('/chat', ChatController::class)->middleware('throttle:chat')->name('chat');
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
        Route::post('/plans/{plan}/approve', [PlanController::class, 'approve'])->whereNumber('plan')->can('view', 'plan')->name('plans.approve');
        Route::post('/plans/{plan}/reject', [PlanController::class, 'reject'])->whereNumber('plan')->can('view', 'plan')->name('plans.reject');
    });
});
