<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/** Comprueba la conexión y que el tenant de `X-Tenant` existe. */
class StatusController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['status' => 'ok', 'tenant' => ['id' => tenant('id')]]);
    }
}
