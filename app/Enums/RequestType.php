<?php

namespace App\Enums;

/** Qué pide un mensaje del chat, según RequestClassifier. Decide qué herramientas recibe el agente principal. */
enum RequestType: string
{
    case Question = 'consulta';
    case Plan = 'plan';
    case Memory = 'memoria';
    /** No se sabe: el agente principal recibe todo. */
    case Unsure = 'duda';

    public function needsPlanTool(): bool
    {
        return in_array($this, [self::Plan, self::Unsure], true);
    }
}
