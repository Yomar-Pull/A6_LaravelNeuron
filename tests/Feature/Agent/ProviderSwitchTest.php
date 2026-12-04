<?php

namespace Tests\Feature\Agent;

use App\Models\AiKey;
use App\Models\AiProvider;
use App\Models\Conversation;
use App\Models\PlanProposal;
use App\Models\User;
use App\Neuron\ConversationTurn;
use App\Neuron\StopSignal;
use App\Neuron\TurnResult;
use Laravel\Passport\Passport;
use Symfony\Component\Process\Process;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Los riesgos de pasar de un proveedor a otro, con los proveedores reales de NeuronAI contra un
 * servidor falso (tests/Support/fake-providers.php) que guarda lo que recibe:
 *
 * 1. Si Anthropic cae a mitad de una conversación que ya tiene una llamada a herramienta, OpenAI recibe
 *    ese historial bien traducido: la llamada y su resultado, emparejados por id.
 * 2. Con una clave de un proveedor compatible con OpenAI, el agente le envía `registrar_plan` en el
 *    formato de OpenAI y el plan que ese proveedor propone queda esperando la aprobación.
 *
 * Con los datos del seeder, luis tiene el agente coder y el repo web.
 */
class ProviderSwitchTest extends TestCase
{
    use InteractsWithTenants;
    private const PLAN = ['pipelineId' => 'web-1', 'stages' => [
        ['id' => 'web', 'prompt' => 'Actualiza el formulario', 'agent' => 'coder', 'repository' => 'web', 'dependsOn' => [], 'paths' => ['src/']],
    ]];
    private User $luis;
    private Conversation $conversation;
    private string $openAiLog;
    private string $anthropicCalls;
    private ?Process $server = null;
    private int $port;
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndEnterYomar();
        $this->luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->conversation = Conversation::factory()->for($this->luis)->create();
        $this->openAiLog = (string) tempnam(sys_get_temp_dir(), 'a6-openai-');
        $this->anthropicCalls = (string) tempnam(sys_get_temp_dir(), 'a6-anthropic-');
        $this->port = self::freePort();
        config([
            'agent.model.base_url' => "http://127.0.0.1:{$this->port}/v1",
        ]);
        AiProvider::query()->where('nombre', 'openai_compatible')->update(['habilitado' => true, 'modelo' => 'gpt-fake']);
        Passport::actingAs($this->luis);
    }
    protected function tearDown(): void
    {
        $this->server?->stop(1);
        @unlink($this->openAiLog);
        @unlink($this->anthropicCalls);
        parent::tearDown();
    }
    public function test_when_anthropic_falls_mid_conversation_openai_receives_the_tool_call_and_its_result(): void
    {
        $this->startServer(openAiMode: 'text');
        $this->key('anthropic', 'sk-ant-clave-de-luis-000000');
        $this->key('openai_compatible', 'sk-openai-clave-de-luis-0000', "http://127.0.0.1:{$this->port}/v1");

        // Anthropic propone el plan y el turno queda esperando la decisión.
        $this->send('Actualiza la web');
        $this->assertSame('toolu_01fake', PlanProposal::query()->sole()->accion_id);
        // Al rechazarlo, el modelo debe recibir el motivo: Anthropic responde 503 y contesta OpenAI.
        app(ConversationTurn::class)->decide($this->conversation, [['id' => 'toolu_01fake', 'decision' => 'rechazar', 'motivo' => 'Solo el formulario de contacto']]);
        $this->assertSame('Respuesta de OpenAI', collect($this->getJson("/api/conversations/{$this->conversation->id}/messages")->json('data'))->last()['content']);

        $messages = $this->openAiRequests()[0]['messages'];
        $call = collect($messages)->first(fn (array $message) => ($message['tool_calls'] ?? []) !== []);
        $this->assertNotNull($call, 'OpenAI no recibió la llamada a herramienta que hizo Anthropic.');
        $this->assertSame('assistant', $call['role']);
        $this->assertSame('toolu_01fake', $call['tool_calls'][0]['id']);
        $this->assertSame('registrar_plan', $call['tool_calls'][0]['function']['name']);
        $this->assertSame(self::PLAN, json_decode($call['tool_calls'][0]['function']['arguments'], true));
        $result = collect($messages)->first(fn (array $message) => $message['role'] === 'tool');
        $this->assertNotNull($result, 'OpenAI no recibió el resultado de la herramienta.');
        $this->assertSame('toolu_01fake', $result['tool_call_id']);
        $this->assertStringContainsString('Solo el formulario de contacto', json_encode($result['content'], JSON_UNESCAPED_UNICODE));
        // El resultado va justo después de su llamada, como exige OpenAI.
        $this->assertSame(array_search($call, $messages, true) + 1, array_search($result, $messages, true));
    }
    public function test_an_openai_compatible_provider_gets_the_plan_tool_and_its_plan_waits_for_approval(): void
    {
        $this->startServer(openAiMode: 'plan');
        $this->key('openai_compatible', 'sk-openai-clave-de-luis-0000', "http://127.0.0.1:{$this->port}/v1");

        $plans = $this->send('Actualiza la web')->plans;
        $this->assertSame(self::PLAN, $plans[0]->plan);

        $tools = collect($this->openAiRequests()[0]['tools'] ?? []);
        $tool = $tools->first(fn (array $tool) => ($tool['function']['name'] ?? null) === 'registrar_plan');
        $this->assertNotNull($tool, 'El proveedor no recibió la herramienta registrar_plan.');
        $this->assertSame('function', $tool['type']);
        // Con las opciones del usuario: solo el agente y los repos que tiene.
        $this->assertSame(['coder'], $tool['function']['parameters']['properties']['stages']['items']['properties']['agent']['enum']);
        $this->assertEqualsCanonicalizing(['api', 'web'], $tool['function']['parameters']['properties']['stages']['items']['properties']['repository']['enum']);
    }
    public function test_a_reply_stopped_halfway_keeps_what_was_written(): void
    {
        $this->startServer(openAiMode: 'partes');
        $this->key('openai_compatible', 'sk-openai-clave-de-luis-0000', "http://127.0.0.1:{$this->port}/v1");
        $events = app(ConversationTurn::class)->stream($this->conversation, 'Cuenta hasta tres');

        $seen = '';
        foreach ($events as [$name, $data]) {
            $seen .= $name === 'delta' ? $data['text'] : '';
            // El usuario pulsa detener apenas ve la primera palabra.
            StopSignal::request($this->conversation->id);
        }

        $this->assertSame('Uno ', $seen);
        $this->assertSame('Uno ', $this->getJson("/api/conversations/{$this->conversation->id}/messages")->json('data.1.content'));
    }

    private function send(string $message): TurnResult
    {
        $events = app(ConversationTurn::class)->stream($this->conversation, $message);
        foreach ($events as $ignored) {
            // El turno solo avanza al recorrerlo.
        }

        return $events->getReturn();
    }
    private function key(string $provider, string $key, ?string $url = null): void
    {
        AiKey::forceCreate(['user_id' => $this->luis->id, 'proveedor' => $provider, 'clave' => $key, 'url' => $url]);
    }
    private function startServer(string $openAiMode): void
    {
        $this->server = new Process(['php', '-S', "127.0.0.1:{$this->port}", base_path('tests/Support/fake-providers.php')], base_path(), [
            'FAKE_PLAN' => json_encode(self::PLAN),
            'FAKE_OPENAI_LOG' => $this->openAiLog,
            'FAKE_OPENAI_MODE' => $openAiMode,
            'FAKE_ANTHROPIC_CALLS' => $this->anthropicCalls,
        ]);
        $this->server->start();
        // Espera a que el servidor acepte conexiones.
        $deadline = microtime(true) + 5;
        while (@fsockopen('127.0.0.1', $this->port) === false) {
            if (microtime(true) > $deadline) {
                $this->fail('El servidor falso no arrancó: '.$this->server->getErrorOutput());
            }
            usleep(50_000);
        }
    }
    /** @return list<array<string, mixed>> los pedidos que recibió el proveedor compatible con OpenAI */
    private function openAiRequests(): array
    {
        $lines = array_filter(explode("\n", (string) file_get_contents($this->openAiLog)));
        $this->assertNotEmpty($lines, 'El proveedor compatible con OpenAI no recibió ningún pedido.');

        return array_values(array_map(fn (string $line) => json_decode($line, true), $lines));
    }
    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }
}
