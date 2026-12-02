<?php

namespace Tests\Concerns;

use App\Models\Conversation;
use Illuminate\Testing\TestResponse;

trait ReadsServerEvents
{
    /**
     * Envía un mensaje a la conversación y lee el stream hasta el final.
     *
     * @return list<array{string, array<string, mixed>}>
     */
    private function chat(Conversation $conversation, string $message): array
    {
        $events = self::events($this->postJson('/api/chat', ['message' => $message, 'conversationId' => $conversation->id])->assertOk());
        $this->assertSame('done', end($events)[0]);

        return $events;
    }

    /** @param  list<array{string, array<string, mixed>}>  $events */
    private static function answer(array $events): string
    {
        return implode('', array_map(fn (array $event) => $event[0] === 'delta' ? $event[1]['text'] : '', $events));
    }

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
