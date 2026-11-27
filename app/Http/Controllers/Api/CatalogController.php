<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Plans\PlanCatalog;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Lo que el usuario puede delegar ahora en el tenant de la ruta: los mismos datos que recibe el agente. */
class CatalogController extends Controller
{
    public function __invoke(Request $request, TenantContext $tenant, PlanCatalog $catalog): JsonResource
    {
        return JsonResource::make($catalog->for($tenant->id(), $request->user()->id)->toArray());
    }
}
