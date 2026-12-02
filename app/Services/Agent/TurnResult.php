<?php

namespace App\Services\Agent;

/**
 * Lo que devuelve un turno, sin tipos de NeuronAI: la API no depende de la librería. Si el turno quedó
 * en pausa, `pendingApprovals` trae lo que el usuario debe aprobar o rechazar; si terminó, está vacío.
 */
final readonly class TurnResult
{
    /**
     * @param  list<array{role: string, content: mixed}>  $messages  el historial completo de la conversación
     * @param  list<array{id: string, herramienta: string, motivo: ?string, argumentos: array<string, mixed>, planId: ?int, texto: ?string}>  $pendingApprovals  `planId`: el plan propuesto (planes_propuestos); `texto`: ese plan entero en Markdown
     */
    /**
     * @param  ?string  $model  el modelo que respondió (si una clave falló, el de la que respondió en su lugar)
     * @param  bool  $fromBackup  si respondió una clave de respaldo porque la primera falló
     */
    public function __construct(public string $answer, public array $messages, public array $pendingApprovals = [], public ?string $model = null, public bool $fromBackup = false) {}
}
