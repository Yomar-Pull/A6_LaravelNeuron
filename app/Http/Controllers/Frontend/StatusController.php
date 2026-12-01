<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;

/** Comprueba la conexión y que el tenant de `X-Tenant` existe. */
class StatusController extends Controller
{
    public function __invoke(TenantContext $context): JsonResponse
    {
        return response()->json(['status' => 'ok', 'tenant' => ['id' => $context->tenant()->slug]]);
    }
}
