<?php

/*
 * Un servidor que responde como la API de mensajes de Anthropic, tardando FAKE_ANTHROPIC_DELAY
 * segundos. Lo usan los tests que levantan workers reales: así varias etapas esperan al "modelo" al
 * mismo tiempo sin llave ni red. Se arranca con `php -S`, uno por worker.
 *
 * FAKE_ANTHROPIC_LOG anota el primer mensaje de cada llamada; FAKE_ANTHROPIC_KEY_LOG, ese mensaje y
 * la clave (`x-api-key`) con la que llegó.
 *
 * Si la petición pide `stream`, responde como el streaming de Anthropic (server-sent events): la
 * respuesta `Hecho: <mensaje>` palabra por palabra, una cada FAKE_ANTHROPIC_DELAY segundos.
 */

$request = json_decode((string) file_get_contents('php://input'), true) ?? [];
$first = $request['messages'][0]['content'] ?? '';
$text = is_array($first) ? ($first[0]['text'] ?? '') : $first;

if ($log = getenv('FAKE_ANTHROPIC_LOG')) {
    file_put_contents($log, $text."\n", FILE_APPEND | LOCK_EX);
}
if ($keyLog = getenv('FAKE_ANTHROPIC_KEY_LOG')) {
    file_put_contents($keyLog, $text."\t".($_SERVER['HTTP_X_API_KEY'] ?? '')."\n", FILE_APPEND | LOCK_EX);
}

if ($request['stream'] ?? false) {
    header('Content-Type: text/event-stream');
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    $send = function (string $type, array $data): void {
        echo "event: {$type}\ndata: ".json_encode(['type' => $type, ...$data])."\n\n";
        flush();
    };
    $send('message_start', ['message' => ['id' => 'msg_'.bin2hex(random_bytes(8)), 'usage' => ['input_tokens' => 1, 'output_tokens' => 0]]]);
    $send('content_block_start', ['index' => 0, 'content_block' => ['type' => 'text', 'text' => '']]);
    foreach (explode(' ', "Hecho: {$text}") as $i => $word) {
        sleep((int) (getenv('FAKE_ANTHROPIC_DELAY') ?: 1));
        $send('content_block_delta', ['index' => 0, 'delta' => ['type' => 'text_delta', 'text' => ($i > 0 ? ' ' : '').$word]]);
    }
    $send('content_block_stop', ['index' => 0]);
    $send('message_delta', ['delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]]);
    $send('message_stop', []);

    return;
}

sleep((int) (getenv('FAKE_ANTHROPIC_DELAY') ?: 3));

header('Content-Type: application/json');
echo json_encode([
    'id' => 'msg_'.bin2hex(random_bytes(8)),
    'type' => 'message',
    'role' => 'assistant',
    'model' => 'fake',
    'content' => [['type' => 'text', 'text' => "Hecho: {$text}"]],
    'stop_reason' => 'end_turn',
    'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
]);
