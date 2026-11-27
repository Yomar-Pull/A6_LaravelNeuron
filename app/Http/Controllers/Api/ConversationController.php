<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ConversationResource;
use App\Models\Conversation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Conversaciones del usuario dentro del tenant de la ruta. El modelo ya filtra por ese tenant;
 * las de otros miembros no existen para él (ConversationPolicy).
 */
class ConversationController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return ConversationResource::collection(
            $request->user()->conversations()->orderByDesc('updated_at')->orderByDesc('id')->paginate(50)
        );
    }

    public function store(Request $request): ConversationResource
    {
        $validated = $request->validate([
            'titulo' => ['nullable', 'string', 'max:200'],
        ]);

        // El tenant lo pone el contexto y el autor es el usuario del token: el cliente no elige ninguno.
        $conversation = new Conversation(['titulo' => $validated['titulo'] ?? null]);
        $conversation->user()->associate($request->user());
        $conversation->save();

        return new ConversationResource($conversation);
    }

    public function show(Conversation $conversation): ConversationResource
    {
        return new ConversationResource($conversation);
    }
}
