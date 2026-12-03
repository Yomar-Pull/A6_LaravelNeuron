<?php

/*
 * Un servidor que responde como la API de mensajes de Anthropic, tardando FAKE_ANTHROPIC_DELAY
 * segundos. Lo usan los tests que levantan workers reales: así varias etapas esperan al "modelo" al
 * mismo tiempo sin llave ni red. Se arranca con `php -S`, uno por worker.
 *
 * FAKE_ANTHROPIC_LOG anota el primer mensaje de cada llamada; FAKE_ANTHROPIC_KEY_LOG, ese mensaje y
 * la clave (`x-api-key`) con la que llegó. Una clave que empieza con "caida-" recibe un 503.
 *
 * Si la petición pide `stream`, responde `Hecho: <mensaje>` como el streaming de Anthropic. Con
 * FAKE_ANTHROPIC_WORDS va palabra por palabra, una cada FAKE_ANTHROPIC_DELAY segundos; sin ella, entera
 * después de FAKE_ANTHROPIC_DELAY, como cuando no pide stream (las etapas).
 *
 * Con FAKE_ANTHROPIC_TOOL_STEPS, en streaming, pide esa cantidad de veces la herramienta
 * `listar_archivos` (o la de FAKE_ANTHROPIC_TOOL, con FAKE_ANTHROPIC_TOOL_INPUT), una por llamada, antes de responder. El paso se cuenta en el historial que llega, y
 * FAKE_ANTHROPIC_LOG lo anota en lugar del mensaje: un paso que se repite sale dos veces.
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
$toolSteps = (int) getenv('FAKE_ANTHROPIC_TOOL_STEPS');
$step = count(array_filter($request['messages'] ?? [], fn (array $message) => $message['role'] === 'assistant')) + 1;
if ($log = getenv('FAKE_ANTHROPIC_LOG')) {
    file_put_contents($log, ($toolSteps > 0 ? "paso {$step}" : $text)."\n", FILE_APPEND | LOCK_EX);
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
    if ($step <= $toolSteps) {
        sleep((int) (getenv('FAKE_ANTHROPIC_DELAY') ?: 1));
        $send('content_block_start', ['index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => "toolu_{$step}", 'name' => getenv('FAKE_ANTHROPIC_TOOL') ?: 'listar_archivos', 'input' => new stdClass]]);
        $send('content_block_delta', ['index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => getenv('FAKE_ANTHROPIC_TOOL_INPUT') ?: '{}']]);
        $send('content_block_stop', ['index' => 0]);
        $send('message_delta', ['delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 1]]);
        $send('message_stop', []);

        return;
    }
    $send('content_block_start', ['index' => 0, 'content_block' => ['type' => 'text', 'text' => '']]);
    foreach (getenv('FAKE_ANTHROPIC_WORDS') ? explode(' ', "Hecho: {$text}") : ["Hecho: {$text}"] as $i => $word) {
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
