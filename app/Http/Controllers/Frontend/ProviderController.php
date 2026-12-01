<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/** Los proveedores de IA para los que el usuario puede guardar una clave (AGENT_PROVIDERS). */
class ProviderController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'data' => array_map(fn (string $name) => ['name' => $name], config('agent.providers.enabled')),
        ]);
    }
}
