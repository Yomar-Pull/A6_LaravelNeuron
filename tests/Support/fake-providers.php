<?php

/*
 * Un servidor que responde como Anthropic (/v1/messages) y como una API compatible con OpenAI
 * (/v1/chat/completions), sin red ni claves. Lo usa ProviderSwitchTest para ver qué recibe cada
 * proveedor cuando el agente pasa de uno a otro. Se arranca con `php -S 127.0.0.1:<puerto> fake-providers.php`.
 *
 * - Anthropic: la primera llamada propone el plan de FAKE_PLAN con `registrar_plan`; las demás responden 503.
 * - OpenAI: guarda cada pedido en FAKE_OPENAI_LOG (una línea JSON por pedido). Con FAKE_OPENAI_MODE=plan
 *   propone el plan con una llamada a herramienta; con `partes` responde «Uno dos tres» en tres eventos;
 *   si no, responde con texto.
 */

$body = (string) file_get_contents('php://input');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$plan = json_decode((string) getenv('FAKE_PLAN'), true);
$stream = json_decode($body, true)['stream'] ?? false;
$sse = function (array $event): void {
    echo isset($event['type']) ? "event: {$event['type']}\n" : '';
    echo 'data: '.json_encode($event)."\n\n";
};
header('Content-Type: application/json');

if (str_ends_with($path, '/messages')) {
    $counter = getenv('FAKE_ANTHROPIC_CALLS');
    $calls = (int) @file_get_contents($counter);
    file_put_contents($counter, (string) ($calls + 1));
    if ($calls > 0) {
        http_response_code(503);
        echo json_encode(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']]);

        return;
    }
    if ($stream) {
        header('Content-Type: text/event-stream');
        $sse(['type' => 'message_start', 'message' => ['id' => 'msg_fake_1', 'usage' => ['input_tokens' => 1, 'output_tokens' => 0]]]);
        $sse(['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_01fake', 'name' => 'registrar_plan', 'input' => new stdClass]]);
        $sse(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => json_encode($plan)]]);
        $sse(['type' => 'content_block_stop', 'index' => 0]);
        $sse(['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 1]]);
        $sse(['type' => 'message_stop']);

        return;
    }
    echo json_encode([
        'id' => 'msg_fake_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'fake',
        'content' => [['type' => 'tool_use', 'id' => 'toolu_01fake', 'name' => 'registrar_plan', 'input' => $plan]],
        'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
    ]);

    return;
}

if (str_ends_with($path, '/chat/completions')) {
    file_put_contents(getenv('FAKE_OPENAI_LOG'), $body."\n", FILE_APPEND | LOCK_EX);
    $message = getenv('FAKE_OPENAI_MODE') === 'plan'
        ? ['role' => 'assistant', 'content' => null, 'tool_calls' => [[
            'id' => 'call_fake_1', 'type' => 'function',
            'function' => ['name' => 'registrar_plan', 'arguments' => json_encode($plan)],
        ]]]
        : ['role' => 'assistant', 'content' => 'Respuesta de OpenAI'];
    if ($stream && getenv('FAKE_OPENAI_MODE') === 'partes') {
        header('Content-Type: text/event-stream');
        foreach (['Uno ', 'dos ', 'tres'] as $part) {
            $sse(['id' => 'chatcmpl-fake', 'choices' => [['index' => 0, 'delta' => ['role' => 'assistant', 'content' => $part], 'finish_reason' => null]]]);
        }
        $sse(['id' => 'chatcmpl-fake', 'choices' => [['index' => 0, 'delta' => new stdClass, 'finish_reason' => 'stop']]]);
        echo "data: [DONE]\n\n";

        return;
    }
    if ($stream) {
        header('Content-Type: text/event-stream');
        if (isset($message['tool_calls'])) {
            $message['tool_calls'][0]['index'] = 0;
        }
        $finish = isset($message['tool_calls']) ? 'tool_calls' : 'stop';
        $sse(['id' => 'chatcmpl-fake', 'choices' => [['index' => 0, 'delta' => $message, 'finish_reason' => null]]]);
        $sse(['id' => 'chatcmpl-fake', 'choices' => [['index' => 0, 'delta' => new stdClass, 'finish_reason' => $finish]]]);
        echo "data: [DONE]\n\n";

        return;
    }
    echo json_encode([
        'id' => 'chatcmpl-fake', 'object' => 'chat.completion', 'model' => 'gpt-fake',
        'choices' => [['index' => 0, 'message' => $message, 'finish_reason' => isset($message['tool_calls']) ? 'tool_calls' : 'stop']],
        'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
    ]);

    return;
}

http_response_code(404);
echo json_encode(['error' => "Ruta desconocida: {$path}"]);
