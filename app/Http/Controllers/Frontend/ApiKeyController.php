<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Http\Resources\Frontend\ApiKeyResource;
use App\Models\AiKey;
use App\Services\Agent\ProviderFactory;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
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
        $pageSize = min(max((int) $request->query('pageSize', 20), 1), 100);

        return ApiKeyResource::collection(
            AiKey::query()->where('user_id', $request->user()->id)->orderBy('id')->paginate($pageSize)
        );
    }

    /** Ollama no usa clave; Ollama y las APIs compatibles con OpenAI necesitan la URL de su servidor. */
    public function store(Request $request): ApiKeyResource
    {
        $validated = $request->validate([
            'provider' => ['required', 'string', Rule::in(config('agent.providers.enabled'))],
            'label' => ['nullable', 'string', 'max:100'],
            'key' => ['required_unless:provider,ollama', 'nullable', 'string', 'min:8', 'max:500'],
            'url' => [Rule::requiredIf(in_array($request->input('provider'), ProviderFactory::NEED_URL, true)), 'nullable', 'url', 'max:500'],
        ]);

        $key = new AiKey([
            'proveedor' => $validated['provider'],
            'etiqueta' => $validated['label'] ?? 'Personal',
            'clave' => $validated['key'] ?? '',
            'url' => $validated['url'] ?? null,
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
            'url' => ['sometimes', 'nullable', 'url', 'max:500'],
        ]);

        $apiKey->fill(array_filter([
            'etiqueta' => $validated['label'] ?? null,
            'habilitada' => $validated['isEnabled'] ?? null,
            'clave' => $validated['key'] ?? null,
        ], fn (mixed $value) => $value !== null));
        if (array_key_exists('url', $validated)) {
            $apiKey->url = $validated['url'];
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
