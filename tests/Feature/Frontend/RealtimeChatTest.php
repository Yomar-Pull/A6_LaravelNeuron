<?php

namespace Tests\Feature\Frontend;

use App\Models\AgentMessage;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Q01: un mensaje llega en tiempo real al frontend y la conversación se guarda con el usuario y el
 * tenant correctos.
 *
 * A diferencia de FrontendChatTest (dentro de PHPUnit, que lee la respuesta entera al final), aquí
 * hay un servidor HTTP real de Laravel y un modelo que escribe una palabra por segundo
 * (tests/Support/fake-anthropic.php). El cliente lee el stream como el navegador y anota cuándo llega
 * cada evento: si algo junta la respuesta antes de enviarla, el primer fragmento llega al final.
 */
class RealtimeChatTest extends TestCase
{
    private const WORD_SECONDS = 1;
    private string $database;
    private string $baseUrl;
    /** @var list<Process> */
    private array $processes = [];
    protected function setUp(): void
    {
        parent::setUp();
        $this->database = tempnam(sys_get_temp_dir(), 'a6-tiempo-real-').'.sqlite';
        touch($this->database);
        $env = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $this->database,
            'QUEUE_CONNECTION' => 'sync',
            'CACHE_STORE' => 'file',
        ];
        (new Process(['php', 'artisan', 'migrate:fresh', '--seed', '--force'], base_path(), $env))->mustRun();
        config(['database.connections.sqlite.database' => $this->database]);
        DB::purge('sqlite');

        $modelPort = self::freePort();
        $this->start(['php', '-S', "127.0.0.1:{$modelPort}", base_path('tests/Support/fake-anthropic.php')], [
            'FAKE_ANTHROPIC_DELAY' => (string) self::WORD_SECONDS,
            'FAKE_ANTHROPIC_WORDS' => '1',
        ]);
        // Como `php artisan serve`: el servidor de PHP desde public/, con el router de Laravel.
        $appPort = self::freePort();
        $this->start(['php', '-S', "127.0.0.1:{$appPort}", base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')], [
            ...$env,
            'AGENT_BASE_URL' => "http://127.0.0.1:{$modelPort}/v1",
        ], public_path());
        $this->baseUrl = "http://127.0.0.1:{$appPort}/api";
        $this->waitForServer();
    }
    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            $process->stop(2);
        }
        DB::purge('sqlite');
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->database.$suffix);
        }
        parent::tearDown();
    }
    public function test_the_answer_arrives_while_the_model_writes_it_and_the_conversation_stays_with_its_user_and_tenant(): void
    {
        $yomar = Tenant::query()->where('slug', 'yomar')->firstOrFail();
        app(TenantContext::class)->set($yomar);
        $luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->giveAiKey($luis);
        $token = $this->login('yomar', 'luis@example.com');

        $events = $this->chat('yomar', $token, 'uno dos tres cuatro');

        // "Hecho: uno dos tres cuatro" son 5 palabras, una por segundo: el primer fragmento llega
        // unos 4 segundos antes del final, no todo junto al terminar.
        $deltas = array_values(array_filter($events, fn (array $event) => $event['event'] === 'delta'));
        $done = end($events);
        $this->assertSame('done', $done['event']);
        $this->assertCount(5, $deltas);
        $this->assertSame('Hecho: uno dos tres cuatro', implode('', array_map(fn (array $event) => $event['data']['text'], $deltas)));
        $this->assertGreaterThan(3 * self::WORD_SECONDS, $done['at'] - $deltas[0]['at']);

        // La conversación y su historial quedaron con el usuario y el tenant del token y de X-Tenant.
        $conversation = Conversation::withoutTenantScope()->findOrFail($done['data']['conversationId']);
        $this->assertSame([$luis->id, $yomar->id], [$conversation->user_id, $conversation->tenant_id]);
        $history = AgentMessage::withoutTenantScope()->where('thread_id', $conversation->id)->get();
        $this->assertSame(['user', 'assistant'], $history->pluck('role')->all());
        $this->assertSame([$yomar->id], $history->pluck('tenant_id')->unique()->values()->all());
    }
    public function test_the_token_of_one_tenant_does_not_open_a_conversation_in_another(): void
    {
        $token = $this->login('yomar', 'luis@example.com');

        $response = $this->request('POST', '/chat', 'otro-tenant', $token, ['message' => 'Hola']);

        $this->assertSame(401, $response['status']);
        $this->assertSame(0, Conversation::withoutTenantScope()->count());
    }
    private function login(string $tenant, string $email): string
    {
        $response = $this->request('POST', '/auth/login', $tenant, null, ['email' => $email, 'password' => 'password']);
        $this->assertSame(200, $response['status'], $response['body']);

        return json_decode($response['body'], true)['token'];
    }
    /**
     * Envía el mensaje y lee el stream como el frontend, anotando cuándo llega cada evento.
     *
     * @return list<array{event: string, data: array<string, mixed>, at: float}>
     */
    private function chat(string $tenant, string $token, string $message): array
    {
        $stream = fopen($this->baseUrl.'/chat', 'r', false, $this->context('POST', $tenant, $token, ['message' => $message]));
        $this->assertIsResource($stream);
        $events = [];
        $name = null;
        while (($line = fgets($stream)) !== false) {
            $line = rtrim($line, "\n");
            if (str_starts_with($line, 'event: ')) {
                $name = substr($line, 7);
            } elseif (str_starts_with($line, 'data: ')) {
                $events[] = ['event' => $name, 'data' => json_decode(substr($line, 6), true), 'at' => microtime(true)];
            }
        }
        fclose($stream);

        return $events;
    }
    /**
     * @param  array<string, mixed>  $body
     * @return array{status: int, body: string}
     */
    private function request(string $method, string $path, string $tenant, ?string $token, array $body): array
    {
        $content = (string) @file_get_contents($this->baseUrl.$path, false, $this->context($method, $tenant, $token, $body));
        preg_match('{HTTP/\S+ (\d{3})}', $http_response_header[0] ?? '', $status);

        return ['status' => (int) ($status[1] ?? 0), 'body' => $content];
    }
    /**
     * @param  array<string, mixed>  $body
     * @return resource
     */
    private function context(string $method, string $tenant, ?string $token, array $body)
    {
        $headers = ['Content-Type: application/json', 'Accept: application/json', "X-Tenant: {$tenant}"];
        if ($token !== null) {
            $headers[] = "Authorization: Bearer {$token}";
        }

        return stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => json_encode($body),
            'ignore_errors' => true,
            'timeout' => 30,
        ]]);
    }
    private function waitForServer(): void
    {
        $deadline = microtime(true) + 10;
        while (@file_get_contents($this->baseUrl.'/status', false, stream_context_create(['http' => ['header' => 'X-Tenant: yomar', 'ignore_errors' => true]])) === false) {
            if (microtime(true) > $deadline) {
                $this->fail('El servidor no arrancó: '.implode("\n", array_map(fn (Process $p) => $p->getErrorOutput(), $this->processes)));
            }
            usleep(100_000);
        }
    }
    /** @param  array<string, string>  $env */
    private function start(array $command, array $env, ?string $directory = null): Process
    {
        $process = new Process($command, $directory ?? base_path(), $env);
        $process->start();
        $this->processes[] = $process;

        return $process;
    }
    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }
}
