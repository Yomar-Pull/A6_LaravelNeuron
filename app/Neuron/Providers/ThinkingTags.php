<?php

namespace App\Neuron\Providers;

/**
 * Separa la respuesta de lo que un modelo escribe entre `<thinking>` y `</thinking>`, aunque la
 * etiqueta llegue partida en varios trozos.
 */
final class ThinkingTags
{
    private string $buffer = '';

    private bool $inside = false;

    /** @return list<array{'delta'|'thinking', string}> */
    public function feed(string $text): array
    {
        $this->buffer .= $text;
        $pieces = [];
        while (true) {
            $tag = $this->inside ? '</thinking>' : '<thinking>';
            $position = strpos($this->buffer, $tag);
            // Sin la etiqueta, se guarda solo un final que podría ser su comienzo.
            $end = $position === false ? strlen($this->buffer) - $this->partial($tag) : $position;
            if ($end > 0) {
                $pieces[] = [$this->inside ? 'thinking' : 'delta', substr($this->buffer, 0, $end)];
            }
            $this->buffer = substr($this->buffer, $position === false ? $end : $end + strlen($tag));
            if ($position === false) {
                return $pieces;
            }
            $this->inside = ! $this->inside;
        }
    }

    /** @return list<array{'delta'|'thinking', string}> lo que quedó guardado al terminar */
    public function flush(): array
    {
        $rest = $this->buffer;
        $this->buffer = '';

        return $rest === '' ? [] : [[$this->inside ? 'thinking' : 'delta', $rest]];
    }

    private function partial(string $tag): int
    {
        for ($length = min(strlen($tag) - 1, strlen($this->buffer)); $length > 0; $length--) {
            if (str_ends_with($this->buffer, substr($tag, 0, $length))) {
                return $length;
            }
        }

        return 0;
    }
}
