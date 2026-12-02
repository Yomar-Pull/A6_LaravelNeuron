<?php

/*
 * Un servidor que responde como la API de mensajes de Anthropic, tardando FAKE_ANTHROPIC_DELAY
 * segundos. Lo usan los tests que levantan workers reales: así varias etapas esperan al "modelo" al
 * mismo tiempo sin llave ni red. Se arranca con `php -S`, uno por worker.
 *
 * FAKE_ANTHROPIC_LOG anota el primer mensaje de cada llamada; FAKE_ANTHROPIC_KEY_LOG, ese mensaje y
 * la clave (`x-api-key`) con la que llegó. Una clave que empieza con "caida-" recibe un 503.
 */

$request = json_decode((string) file_get_contents('php://input'), true) ?? [];
$first = $request['messages'][0]['content'] ?? '';
$text = is_array($first) ? ($first[0]['text'] ?? '') : $first;

$key = $_SERVER['HTTP_X_API_KEY'] ?? '';
if ($keyLog = getenv('FAKE_ANTHROPIC_KEY_LOG')) {
    file_put_contents($keyLog, $text."\t".$key."\n", FILE_APPEND | LOCK_EX);
}
// Una clave que empieza con "caida-" simula un proveedor caído: 503 al instante. No cuenta como llamada
// al modelo en FAKE_ANTHROPIC_LOG, así el agente pasa a la siguiente clave del usuario.
if (str_starts_with($key, 'caida-')) {
    http_response_code(503);
    header('Content-Type: application/json');
    echo '{"type":"error","error":{"type":"overloaded_error","message":"Overloaded"}}';

    return;
}
if ($log = getenv('FAKE_ANTHROPIC_LOG')) {
    file_put_contents($log, $text."\n", FILE_APPEND | LOCK_EX);
}

sleep((int) (getenv('FAKE_ANTHROPIC_DELAY') ?: 3));

if ($request['stream'] ?? false) {
    header('Content-Type: text/event-stream');
    foreach ([
        ['type' => 'message_start', 'message' => ['id' => 'msg_'.bin2hex(random_bytes(8)), 'type' => 'message', 'role' => 'assistant', 'model' => 'fake', 'content' => [], 'usage' => ['input_tokens' => 1, 'output_tokens' => 0]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => "Hecho: {$text}"]],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]],
        ['type' => 'message_stop'],
    ] as $event) {
        echo "event: {$event['type']}\ndata: ".json_encode($event)."\n\n";
    }

    return;
}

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
