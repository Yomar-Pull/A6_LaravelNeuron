<?php

namespace Tests\Feature\Frontend;

use Illuminate\Testing\TestResponse;

trait ReadsServerEvents
{
    /**
     * Los eventos del stream en orden, como los lee el frontend: bloques separados por una línea en blanco.
     *
     * @return list<array{string, array<string, mixed>}>
     */
    private static function events(TestResponse $response): array
    {
        $blocks = array_filter(explode("\n\n", $response->streamedContent()));

        return array_values(array_map(function (string $block) {
            preg_match('/^event: (.+)\ndata: (.+)$/', $block, $parts);

            return [$parts[1], json_decode($parts[2], true)];
        }, $blocks));
    }
}
