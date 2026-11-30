<?php

use App\Http\Controllers\Api\AiKeyController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\ConversationApprovalController;
use App\Http\Controllers\Api\ConversationController;
use App\Http\Controllers\Api\ConversationMessageController;
use App\Http\Controllers\Api\ConversationPlanController;
use Illuminate\Support\Facades\Route;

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
