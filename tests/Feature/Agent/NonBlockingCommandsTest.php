<?php

namespace Tests\Feature\Agent;

use App\Services\Agent\AnthropicProvider;
use App\Services\Agent\Tools\NonBlockingBashTool;
use NeuronAI\Agent\Agent;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\HttpClient\Amp\AmpHttpClient;
use NeuronAI\Tools\Toolkits\FileSystem\BashTool;
use Symfony\Component\Process\Process;
use Tests\TestCase;

use function Amp\async;
use function Amp\Future\await;

/**
 * Agentes que corren comandos largos (como un git clone o unos tests) dentro del mismo proceso
 * asíncrono. Con NonBlockingBashTool, mientras un comando corre los demás agentes siguen; con el
 * BashTool de NeuronAI, cada comando congela el proceso y los agentes esperan uno detrás de otro.
 *
 * El "modelo" (tests/Support/fake-anthropic-async.php) pide un comando que tarda COMMAND_SECONDS y
 * repite el mensaje del usuario, y luego responde con lo que el comando devolvió.
 */
class NonBlockingCommandsTest extends TestCase
{
    private const MODEL_SECONDS = 1;
    private const COMMAND_SECONDS = 3;
    private Process $server;
    private int $port;
    protected function setUp(): void
    {
        parent::setUp();
        $this->port = self::freePort();
        $this->server = new Process(['php', base_path('tests/Support/fake-anthropic-async.php'), (string) $this->port], base_path(), [
            'FAKE_ANTHROPIC_DELAY' => (string) self::MODEL_SECONDS,
            'FAKE_ANTHROPIC_TOOL' => 'bash',
            'FAKE_ANTHROPIC_COMMAND_SECONDS' => (string) self::COMMAND_SECONDS,
        ]);
        $this->server->start();
        $this->waitForServer();
    }
    protected function tearDown(): void
    {
        $this->server->stop(2);
        parent::tearDown();
    }
    public function test_twenty_agents_run_their_commands_at_the_same_time(): void
    {
        $started = microtime(true);
        $answers = $this->runAgents(20, fn () => new NonBlockingBashTool);
        $elapsed = microtime(true) - $started;

        fwrite(STDERR, sprintf("\n20 agentes con un comando de %d s cada uno, sin bloquear: %.1f s (en serie: %d s)\n",
            self::COMMAND_SECONDS, $elapsed, 20 * self::COMMAND_SECONDS));
        // Una vuelta: modelo, comando y modelo otra vez, todos a la vez.
        $this->assertLessThan(2 * (2 * self::MODEL_SECONDS + self::COMMAND_SECONDS), $elapsed);
        foreach ($answers as $i => $answer) {
            $this->assertStringContainsString("Agente {$i}", $answer);
        }
    }
    public function test_with_the_bash_tool_of_neuronai_each_command_freezes_the_process(): void
    {
        $started = microtime(true);
        $this->runAgents(5, fn () => new BashTool);
        $elapsed = microtime(true) - $started;

        fwrite(STDERR, sprintf("\n5 agentes con el BashTool de NeuronAI: %.1f s\n", $elapsed));
        $this->assertGreaterThanOrEqual(5 * self::COMMAND_SECONDS - 1, $elapsed);
    }
    /**
     * @param  callable(): BashTool  $tool
     * @return list<string> la respuesta final de cada agente
     */
    private function runAgents(int $count, callable $tool): array
    {
        return await(array_map(fn (int $i) => async(function () use ($i, $tool) {
            $provider = (new AnthropicProvider('clave-de-prueba', 'fake', 1024, "http://127.0.0.1:{$this->port}/v1"))
                ->setHttpClient(new AmpHttpClient);
            $agent = Agent::make()->setThreadId("comandos-{$i}")->setAiProvider($provider)->addTool($tool());

            return (string) $agent->chat(new UserMessage("Agente {$i}"))->getMessage()?->getContent();
        }), range(0, $count - 1)));
    }
    private function waitForServer(): void
    {
        $deadline = microtime(true) + 10;
        while (! @fsockopen('127.0.0.1', $this->port)) {
            if (microtime(true) > $deadline) {
                $this->fail('El servidor falso no arrancó: '.$this->server->getErrorOutput());
            }
            usleep(100_000);
        }
    }
    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }
}
