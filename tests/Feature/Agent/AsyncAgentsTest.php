<?php

namespace Tests\Feature\Agent;

use App\Models\AgentMessage;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Agent\AnthropicProvider;
use App\Services\Agent\ConversationAgent;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\HttpClient\Amp\AmpHttpClient;
use NeuronAI\Providers\AIProviderInterface;
use Symfony\Component\Process\Process;
use Tests\TestCase;

use function Amp\async;
use function Amp\Future\await;

/**
 * Muchos agentes en UN solo proceso: con el cliente HTTP asíncrono de NeuronAI (Amp), mientras un
 * agente espera al modelo, los demás avanzan. Con el cliente normal (curl), cada llamada bloquea el
 * proceso y los agentes van uno detrás de otro.
 *
 * El "modelo" es tests/Support/fake-anthropic-async.php: tarda unos segundos y atiende todas las
 * peticiones a la vez. Sin llave ni red.
 */
class AsyncAgentsTest extends TestCase
{
    use RefreshDatabase;
    private const MODEL_SECONDS = 4;
    private Tenant $tenant;
    private User $user;
    private Process $server;
    private int $port;
    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::factory()->create();
        $this->user = User::factory()->for($this->tenant)->create();
        $this->giveAiKey($this->user);
        app(TenantContext::class)->set($this->tenant);
        $this->port = self::freePort();
        $this->server = new Process(['php', base_path('tests/Support/fake-anthropic-async.php'), (string) $this->port], base_path(), [
            'FAKE_ANTHROPIC_DELAY' => (string) self::MODEL_SECONDS,
        ]);
        $this->server->start();
        $this->waitForServer();
    }
    protected function tearDown(): void
    {
        $this->server->stop(2);
        parent::tearDown();
    }
    public function test_one_process_runs_a_hundred_agents_at_the_same_time_with_the_async_client(): void
    {
        $this->useModel(async: true);
        $conversations = Conversation::factory()->count(100)->for($this->tenant)->for($this->user)->create();
        $memoryBefore = memory_get_usage(true);

        $started = microtime(true);
        $answers = await($conversations->map(fn (Conversation $conversation) => async(
            fn () => app(ConversationAgent::class)->for($conversation)->chat(new UserMessage("Tarea {$conversation->id}"))->getMessage()?->getContent()
        ))->all());
        $elapsed = microtime(true) - $started;

        fwrite(STDERR, sprintf("\n100 agentes en un proceso: %.1f s (cada respuesta tarda %d s; en serie serían %d s); memoria extra: %.0f MB\n",
            $elapsed, self::MODEL_SECONDS, 100 * self::MODEL_SECONDS, (memory_get_peak_usage(true) - $memoryBefore) / 1048576));
        $this->assertLessThan(3 * self::MODEL_SECONDS, $elapsed);
        // Cada agente recibió su propia respuesta y guardó su propio historial, sin mezclarse.
        foreach ($conversations->values() as $i => $conversation) {
            $this->assertSame("Hecho: Tarea {$conversation->id}", $answers[$i]);
            $this->assertSame(['user', 'assistant'], AgentMessage::query()->where('thread_id', $conversation->id)->orderBy('id')->pluck('role')->all());
        }
    }
    public function test_with_the_normal_client_the_agents_of_one_process_go_one_after_another(): void
    {
        $this->useModel(async: false);
        $conversations = Conversation::factory()->count(3)->for($this->tenant)->for($this->user)->create();

        $started = microtime(true);
        await($conversations->map(fn (Conversation $conversation) => async(
            fn () => app(ConversationAgent::class)->for($conversation)->chat(new UserMessage('Tarea'))
        ))->all());
        $elapsed = microtime(true) - $started;

        fwrite(STDERR, sprintf("\n3 agentes con el cliente normal: %.1f s\n", $elapsed));
        $this->assertGreaterThanOrEqual(3 * self::MODEL_SECONDS - 1, $elapsed);
    }
    /** Un proveedor nuevo por agente: el proveedor guarda instrucciones y herramientas, no se comparte. */
    private function useModel(bool $async): void
    {
        $this->app->bind(AIProviderInterface::class, function () use ($async) {
            $provider = new AnthropicProvider('clave-de-prueba', 'fake', 1024, "http://127.0.0.1:{$this->port}/v1");

            return $async ? $provider->setHttpClient(new AmpHttpClient) : $provider;
        });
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
