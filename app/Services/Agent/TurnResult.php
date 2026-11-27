<?php

namespace App\Services\Agent;

/** Lo que devuelve un turno, sin tipos de NeuronAI: la API no depende de la librería. */
final readonly class TurnResult
{
    /** @param  list<array{role: string, content: ?string}>  $messages  el historial completo de la conversación */
    public function __construct(public string $answer, public array $messages) {}
}
