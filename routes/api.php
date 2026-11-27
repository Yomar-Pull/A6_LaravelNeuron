<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\ConversationController;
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
            Route::get('/catalogo', CatalogController::class);
        });
    });
});
