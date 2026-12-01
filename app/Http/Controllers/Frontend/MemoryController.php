<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * La memoria del contrato del frontend (GET y DELETE /api/me/memories). A6 todavía no guarda memorias
 * (llegan con T07, T13 y T14), así que responde lo que hay: ninguna. La sección de Ajustes muestra la
 * lista vacía en lugar de un error.
 */
class MemoryController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => []]);
    }

    /** Ninguna memoria existe todavía: cualquier id es 404, como la de otro usuario en el contrato. */
    public function destroy(): never
    {
        abort(404);
    }
}
