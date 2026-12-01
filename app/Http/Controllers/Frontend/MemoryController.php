<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Http\Resources\Frontend\MemoryResource;
use App\Models\Memory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * Lo que el agente recuerda del usuario (guardar_memoria), para que el frontend lo muestre y el usuario
 * pueda borrarlo. Solo las memorias propias, en el tenant de `X-Tenant`.
 */
class MemoryController extends Controller
{
    /** GET /api/me/memories: las generales primero y después las de cada repositorio, como Laravel AI SDK. */
    public function index(Request $request): AnonymousResourceCollection
    {
        return MemoryResource::collection(
            Memory::query()->ofUser($request->user()->id)->orderByRaw('repositorio is not null')->orderBy('repositorio')->orderBy('id')->get()
        );
    }

    /** DELETE /api/me/memories/{memory}: 404 si no es del usuario (MemoryPolicy). */
    public function destroy(Memory $memory): Response
    {
        $memory->delete();

        return response()->noContent();
    }
}
