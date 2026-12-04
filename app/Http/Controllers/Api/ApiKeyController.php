<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ApiKeyResource;
use App\Models\AiKey;
use App\Models\AiProvider;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Number;
use Illuminate\Validation\Rule;

/**
 * Las claves de IA del usuario (contrato del frontend, docs/api.md de A5), en el orden en que el agente
 * las prueba. Se guardan cifradas y nunca se devuelven. Las de otro usuario no existen para él
 * (AiKeyPolicy responde 404).
 */
class ApiKeyController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $pageSize = Number::clamp($request->integer('pageSize', 20), 1, 100);

        return ApiKeyResource::collection(
            AiKey::query()->where('user_id', $request->user()->id)->orderBy('id')->paginate($pageSize)
        );
    }

    /**
     * El proveedor tiene que estar habilitado en el catálogo. La URL es obligatoria si el proveedor no
     * trae una (Ollama, Azure o una API compatible con OpenAI propia), y en los demás no se acepta.
     * Ollama no usa clave. `model` es opcional: sin él, la clave usa el modelo del proveedor.
     */
    public function store(Request $request): ApiKeyResource
    {
        // Se busca antes de validar porque las reglas dependen de él; si no llega como texto, no hay proveedor.
        $name = $request->input('provider');
        $provider = is_string($name) ? AiProvider::query()->enabled()->where('nombre', $name)->first() : null;
        $validated = $request->validate([
            'provider' => ['required', 'string', Rule::in($provider === null ? [] : [$provider->nombre])],
            'label' => ['nullable', 'string', 'max:100'],
            'key' => [Rule::requiredIf($provider?->conector !== 'ollama'), 'nullable', 'string', 'min:8', 'max:500'],
            'url' => self::urlRules($provider),
            'model' => ['nullable', 'string', 'max:200'],
        ]);

        $key = new AiKey([
            'proveedor' => $validated['provider'],
            'etiqueta' => $validated['label'] ?? AiKey::DEFAULT_LABEL,
            'clave' => $validated['key'] ?? '',
            'url' => $validated['url'] ?? null,
            'modelo' => $validated['model'] ?? null,
        ]);
        $key->user_id = $request->user()->id;

        return new ApiKeyResource($this->save($key));
    }

    /** Enviar `key` reemplaza la clave y le quita la marca de inválida. */
    public function update(Request $request, AiKey $apiKey): ApiKeyResource
    {
        $validated = $request->validate([
            'label' => ['sometimes', 'string', 'max:100'],
            'isEnabled' => ['sometimes', 'boolean'],
            'key' => ['sometimes', 'string', 'min:8', 'max:500'],
            'url' => ['sometimes', ...self::urlRules($apiKey->provider)],
            'model' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);

        $apiKey->fill(array_filter([
            'etiqueta' => $validated['label'] ?? null,
            'habilitada' => $validated['isEnabled'] ?? null,
            'clave' => $validated['key'] ?? null,
        ], fn (mixed $value) => $value !== null));
        if (array_key_exists('url', $validated)) {
            $apiKey->url = $validated['url'];
        }
        if (array_key_exists('model', $validated)) {
            $apiKey->modelo = $validated['model'];
        }
        if (isset($validated['key'])) {
            $apiKey->invalida = false;
        }

        return new ApiKeyResource($this->save($apiKey));
    }

    public function destroy(AiKey $apiKey): Response
    {
        $apiKey->delete();

        return response()->noContent();
    }

    /**
     * Solo si el proveedor la necesita: con otra, el usuario elegiría a qué servidor llama el nuestro.
     *
     * @return list<string>
     */
    private static function urlRules(?AiProvider $provider): array
    {
        return $provider?->needsKeyUrl() ? ['required', 'url:http,https', 'max:500'] : ['prohibited'];
    }

    /** Dos claves del mismo proveedor con la misma etiqueta no se distinguirían: 409 CONFLICT. */
    private function save(AiKey $key): AiKey
    {
        try {
            $key->save();
        } catch (UniqueConstraintViolationException) {
            abort(409, 'Ya tienes una clave de ese proveedor con esa etiqueta.');
        }

        return $key;
    }
}
