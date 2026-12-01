<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * La clave 'Personal' del proveedor por defecto (AGENT_PROVIDER) del usuario, en el tenant de la ruta.
 * Cada usuario gestiona solo la suya, y la API nunca la devuelve: solo dice si está configurada. Las
 * demás claves (otros proveedores o etiquetas, para el respaldo) se gestionan en /api/me/api-keys.
 */
class AiKeyController extends Controller
{
    private const LABEL = 'Personal';

    public function show(Request $request): JsonResponse
    {
        return self::respond($this->keyOf($request));
    }
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'clave' => ['required', 'string', 'min:20', 'max:500'],
        ]);
        $key = $this->keyOf($request) ?? new AiKey(['proveedor' => config('agent.model.provider'), 'etiqueta' => self::LABEL]);
        $key->user_id = $request->user()->id;
        $key->clave = $validated['clave'];
        // Una clave nueva vuelve a probarse aunque el proveedor haya rechazado la anterior.
        $key->invalida = false;
        $key->save();

        return self::respond($key);
    }
    public function destroy(Request $request): Response
    {
        $this->keyOf($request)?->delete();

        return response()->noContent();
    }
    private function keyOf(Request $request): ?AiKey
    {
        return AiKey::query()
            ->where('user_id', $request->user()->id)
            ->where('proveedor', config('agent.model.provider'))
            ->where('etiqueta', self::LABEL)
            ->first();
    }
    private static function respond(?AiKey $key): JsonResponse
    {
        return response()->json([
            'proveedor' => config('agent.model.provider'),
            'configurada' => $key !== null,
            'actualizadaEn' => $key?->updated_at?->toIso8601String(),
        ]);
    }
}
