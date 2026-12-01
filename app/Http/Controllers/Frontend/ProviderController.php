<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\AiProvider;
use Illuminate\Http\JsonResponse;

/**
 * Los proveedores de IA para los que el usuario puede guardar una clave: los habilitados en el catálogo
 * (php artisan ia:proveedores). `needsUrl` y `defaultModel` se agregan al contrato de A5; un frontend
 * que solo lee `name` sigue funcionando igual.
 */
class ProviderController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'data' => AiProvider::query()->enabled()->get()->map(fn (AiProvider $provider) => [
                'name' => $provider->nombre,
                'needsUrl' => $provider->needsKeyUrl(),
                'defaultModel' => $provider->modelo,
            ])->all(),
        ]);
    }
}
