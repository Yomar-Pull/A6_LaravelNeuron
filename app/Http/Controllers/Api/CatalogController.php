<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Plans\PlanCatalog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Lo que el usuario puede delegar ahora (`/api/me/catalog`): los mismos datos que recibe el agente. */
class CatalogController extends Controller
{
    public function __invoke(Request $request, PlanCatalog $catalog): JsonResource
    {
        return JsonResource::make($catalog->for($request->user()->id)->toArray());
    }
}
