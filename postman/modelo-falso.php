<?php

/*
 * Un modelo falso para probar interrupciones desde Postman (carpeta 13), gratis y siempre igual. Responde
 * como una API compatible con OpenAI en streaming:
 *
 * - En el chat propone el plan que venga como JSON dentro del mensaje, y después responde «Listo.».
 * - Una etapa cuya tarea dice «tardía» escribe toda su respuesta y tarda 20 s en avisar que terminó.
 * - Una etapa cuya tarea dice «falla» recibe un 503, como un proveedor caído.
 *
 * Cómo se arranca: ver «Postman» en el README. Solo para desarrollo.
 */

$request = json_decode((string) file_get_contents('php://input'), true) ?? [];
$messages = $request['messages'] ?? [];
$users = array_values(array_filter($messages, fn (array $message) => $message['role'] === 'user'));
$content = end($users)['content'] ?? '';
$text = is_array($content) ? implode('', array_column($content, 'text')) : (string) $content;
$tools = array_column(array_column($request['tools'] ?? [], 'function'), 'name');
$isChat = in_array('registrar_plan', $tools, true);

if (! $isChat && str_contains($text, 'falla')) {
    http_response_code(503);
    header('Content-Type: application/json');
    echo json_encode(['error' => ['message' => 'Caído a propósito']]);

    return;
}

header('Content-Type: text/event-stream');
while (ob_get_level() > 0) {
    ob_end_flush();
}
$send = function (array|stdClass $delta, ?string $finish = null): void {
    echo 'data: '.json_encode(['id' => 'chatcmpl-falso', 'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]]])."\n\n";
    flush();
};

$last = end($messages);
if ($isChat && $last['role'] === 'user' && preg_match('/\{.*\}/s', $text, $plan) === 1) {
    $send(['role' => 'assistant', 'content' => null, 'tool_calls' => [[
        'index' => 0, 'id' => 'call_'.bin2hex(random_bytes(6)), 'type' => 'function',
        'function' => ['name' => 'registrar_plan', 'arguments' => $plan[0]],
    ]]]);
    $send(new stdClass, 'tool_calls');
} else {
    $send(['role' => 'assistant', 'content' => $isChat ? 'Listo.' : 'Respuesta completa de la etapa.']);
    if (! $isChat && str_contains($text, 'tardía')) {
        sleep(20);
    }
    $send(new stdClass, 'stop');
}
echo "data: [DONE]\n\n";
