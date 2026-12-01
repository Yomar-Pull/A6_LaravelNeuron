<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * La cuenta de GitHub del contrato del frontend (GET, POST connect y DELETE /api/me/github). A6 no
 * vincula cuentas de GitHub: sus repositorios son carpetas locales (`ruta_raiz`) y no hay una OAuth App
 * configurada. Responde lo que hay: ninguna cuenta vinculada, y vincular una no está disponible.
 */
class GithubController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(['data' => null]);
    }

    /** 501 NOT_IMPLEMENTED: el frontend muestra este mensaje porque no conoce el código. */
    public function connect(): never
    {
        abort(501, 'Vincular GitHub no está disponible en A6: los repositorios son carpetas locales del servidor.');
    }

    /** Sin cuenta vinculada no hay nada que desvincular: termina igual que si la hubiera. */
    public function destroy(): Response
    {
        return response()->noContent();
    }
}
