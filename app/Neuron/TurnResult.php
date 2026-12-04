<?php

namespace App\Neuron;

use App\Models\PlanProposal;

/**
 * Lo que el chat necesita al terminar un turno, sin tipos de NeuronAI: la API no depende de la librería.
 * El texto ya llegó por partes mientras se escribía.
 */
final readonly class TurnResult
{
    /**
     * @param  list<PlanProposal>  $plans  los planes que esperan la decisión del usuario; vacío si el turno terminó
     * @param  ?string  $model  el modelo que respondió (si una clave falló, el de la que respondió en su lugar)
     * @param  bool  $fromBackup  si respondió una clave de respaldo porque la primera falló
     */
    public function __construct(public array $plans = [], public ?string $model = null, public bool $fromBackup = false) {}
}
