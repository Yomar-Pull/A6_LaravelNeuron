<?php

/*
 * Como fake-anthropic.php, pero atiende muchas peticiones a la vez en un solo proceso (Amp): cada
 * conexión espera FAKE_ANTHROPIC_DELAY segundos sin bloquear a las demás. Así el servidor nunca es el
 * cuello de botella de una prueba de concurrencia. Con FAKE_ANTHROPIC_LOG anota el primer mensaje de cada
 * petición, para contar cuántas veces se llamó al modelo por tarea, y con FAKE_ANTHROPIC_KEY_LOG ese mensaje
 * junto a la clave con la que llegó, para comprobar de quién era cada llamada. Uso: php fake-anthropic-async.php <puerto>
 */

require __DIR__.'/../../vendor/autoload.php';

use Amp\Socket\Socket;

use function Amp\async;
use function Amp\delay;
use function Amp\Socket\listen;

$server = listen('127.0.0.1:'.$argv[1]);
$delay = (float) (getenv('FAKE_ANTHROPIC_DELAY') ?: 4);

while ($client = $server->accept()) {
    async(function (Socket $client) use ($delay): void {
        $buffer = '';
        $headerEnd = false;
        while (($chunk = $client->read()) !== null) {
            $buffer .= $chunk;
            $headerEnd = strpos($buffer, "\r\n\r\n");
            if ($headerEnd !== false) {
                preg_match('/content-length:\s*(\d+)/i', substr($buffer, 0, $headerEnd), $length);
                if (strlen($buffer) - $headerEnd - 4 >= (int) ($length[1] ?? 0)) {
                    break;
                }
            }
        }
        $request = json_decode(substr($buffer, (int) $headerEnd + 4), true) ?? [];
        $first = $request['messages'][0]['content'] ?? '';
        $text = is_array($first) ? ($first[0]['text'] ?? '') : $first;
        if ($log = getenv('FAKE_ANTHROPIC_LOG')) {
            file_put_contents($log, $text."\n", FILE_APPEND | LOCK_EX);
        }
        if ($log = getenv('FAKE_ANTHROPIC_KEY_LOG')) {
            preg_match('/^x-api-key:\s*(\S+)/im', substr($buffer, 0, (int) $headerEnd), $key);
            file_put_contents($log, $text."\t".($key[1] ?? '')."\n", FILE_APPEND | LOCK_EX);
        }

        // Con FAKE_ANTHROPIC_TOOL=bash, la primera respuesta pide correr un comando que tarda
        // FAKE_ANTHROPIC_COMMAND_SECONDS y repite el texto del usuario; la segunda devuelve lo que dio.
        $toolResult = null;
        foreach ($request['messages'] ?? [] as $message) {
            foreach (is_array($message['content']) ? $message['content'] : [] as $block) {
                if (($block['type'] ?? null) === 'tool_result') {
                    $result = $block['content'];
                    $toolResult = is_array($result) ? implode('', array_column($result, 'text')) : (string) $result;
                }
            }
        }
        $asksForCommand = getenv('FAKE_ANTHROPIC_TOOL') === 'bash' && $toolResult === null;

        delay($delay);

        $seconds = (int) (getenv('FAKE_ANTHROPIC_COMMAND_SECONDS') ?: 2);
        $body = json_encode([
            'id' => 'msg_'.bin2hex(random_bytes(8)),
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'fake',
            'content' => $asksForCommand
                ? [['type' => 'tool_use', 'id' => 'toolu_'.bin2hex(random_bytes(8)), 'name' => 'bash', 'input' => ['command' => "sleep {$seconds}; echo ".escapeshellarg($text)]]]
                : [['type' => 'text', 'text' => 'Hecho: '.($toolResult ?? $text)]],
            'stop_reason' => $asksForCommand ? 'tool_use' : 'end_turn',
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ]);
        $client->write("HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n".$body);
        $client->end();
    }, $client);
}
