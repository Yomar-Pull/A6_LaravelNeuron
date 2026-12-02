<?php

namespace Tests\Feature\Agent;

use App\Models\AiKey;
use App\Models\ExecutionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Agent\FallbackProvider;
use App\Services\Agent\KeySwitchChunk;
use Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Exceptions\HttpException;
use NeuronAI\HttpClient\HttpRequest;
use NeuronAI\HttpClient\HttpResponse;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Providers\ProviderResponse;
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Tools\ToolCall;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * T03: el agente prueba las claves del usuario en orden y pasa a la siguiente si un proveedor falla.
 * Nunca usa la clave de otro usuario ni de otro tenant, y una clave rechazada (401/403) se marca
 * inválida solo para su dueño.
 */
class FallbackProviderTest extends TestCase
{
    use RefreshDatabase;
    /** @var list<string> las claves con las que se armó un proveedor, en orden */
    private array $built = [];
    protected function setUp(): void
    {
        parent::setUp();
        $this->enableProviders('openai');
    }
    #[TestWith([503])]
    #[TestWith([529])]
    #[TestWith([429])]
    #[TestWith([null])]
    public function test_a_provider_down_or_overloaded_passes_to_the_next_key(?int $status): void
    {
        $rejected = [];
        $fallback = new FallbackProvider([[1, self::failing($status)], [2, new FakeAIProvider(new AssistantMessage('Respondió la segunda'))]], function (int $id) use (&$rejected) {
            $rejected[] = $id;
        });

        $this->assertSame('Respondió la segunda', $fallback->chat(new UserMessage('Hola'))->message()->getContent());
        $this->assertSame([], $rejected);
    }
    #[TestWith([401])]
    #[TestWith([403])]
    public function test_a_rejected_key_is_marked_invalid_and_the_next_one_answers(int $status): void
    {
        $rejected = [];
        $fallback = new FallbackProvider([[7, self::failing($status)], [8, new FakeAIProvider(new AssistantMessage('Respondió la segunda'))]], function (int $id) use (&$rejected) {
            $rejected[] = $id;
        });

        $this->assertSame('Respondió la segunda', $fallback->chat(new UserMessage('Hola'))->message()->getContent());
        $this->assertSame([7], $rejected);
    }
    public function test_a_bad_request_is_not_retried_with_another_key(): void
    {
        $second = new FakeAIProvider(new AssistantMessage('no debería llegar'));
        $fallback = new FallbackProvider([[1, self::failing(400)], [2, $second]], fn () => null);

        $this->expectException(HttpException::class);
        try {
            $fallback->chat(new UserMessage('Hola'));
        } finally {
            $second->assertNothingSent();
        }
    }
    public function test_when_every_key_fails_the_last_error_is_raised(): void
    {
        $fallback = new FallbackProvider([[1, self::failing(503)], [2, self::failing(502)]], fn () => null);

        $this->expectExceptionMessage('HTTP 502');
        $fallback->chat(new UserMessage('Hola'));
    }
    public function test_the_stream_passes_to_the_next_key_only_before_sending_anything(): void
    {
        $before = new FallbackProvider([[1, self::failing(503)], [2, new FakeAIProvider(new AssistantMessage('Hola'))]], fn () => null);
        $chunks = $before->stream(new UserMessage('Hola'));
        $received = iterator_to_array($chunks, false);
        // El cambio de clave se avisa antes de la respuesta.
        $this->assertInstanceOf(KeySwitchChunk::class, array_shift($received));
        $text = implode('', array_map(fn (TextChunk $chunk) => $chunk->content, $received));
        $this->assertSame('Hola', $text);
        $this->assertSame('Hola', $chunks->getReturn()->message()->getContent());

        $second = new FakeAIProvider(new AssistantMessage('no debería llegar'));
        $after = new FallbackProvider([[1, self::failingAfterOneChunk()], [2, $second]], fn () => null);
        $received = [];
        try {
            foreach ($after->stream(new UserMessage('Hola')) as $chunk) {
                $received[] = $chunk->content;
            }
            $this->fail('El error a mitad del stream debía llegar al cliente.');
        } catch (HttpException) {
            $this->assertSame(['Primera parte '], $received);
            $second->assertNothingSent();
        }
    }
    public function test_the_tools_and_instructions_reach_the_key_that_answers(): void
    {
        $second = new FakeAIProvider(new AssistantMessage('Hola'));
        $fallback = new FallbackProvider([[1, self::failing(503)], [2, $second]], fn () => null);

        $fallback->systemPrompt('Eres el orquestador')->chat(new UserMessage('Hola'));

        $second->assertSystemPrompt('Eres el orquestador');
    }
    public function test_each_user_only_ever_uses_their_own_keys_across_tenants(): void
    {
        $yomar = Tenant::factory()->create(['slug' => 'yomar']);
        $other = Tenant::factory()->create(['slug' => 'otro']);
        $users = ['ana' => User::factory()->for($yomar)->create(), 'beto' => User::factory()->for($yomar)->create(), 'carla' => User::factory()->for($other)->create()];
        $providers = [];
        foreach ($users as $name => $user) {
            // La primera clave de cada uno está caída; la segunda responde con su nombre.
            $this->key($user, 'anthropic', "falla-{$name}-0000000000");
            $this->key($user, 'openai', "ok-{$name}-00000000000000");
            $providers["falla-{$name}-0000000000"] = self::failing(503);
            $providers["ok-{$name}-00000000000000"] = new FakeAIProvider(new AssistantMessage("Hola {$name}"));
        }
        $this->bindProviders($providers);

        foreach ($users as $name => $user) {
            $this->built = [];
            Passport::actingAs($user);
            $stream = $this->postJson('/api/chat', ['message' => 'Hola', 'conversationId' => null], ['X-Tenant' => $user->tenant->slug])->assertOk()->streamedContent();

            $this->assertStringContainsString("{$name}", $stream);
            $this->assertSame(["falla-{$name}-0000000000", "ok-{$name}-00000000000000"], $this->built, "El agente de {$name} usó claves que no son suyas.");
        }
    }
    /**
     * Dos claves del mismo proveedor con modelos distintos: si el modelo de la primera está saturado
     * (503), responde el de la segunda, y el chat dice cuál respondió.
     */
    public function test_a_busy_model_passes_to_another_model_and_the_chat_says_which_one_answered(): void
    {
        $this->enableProviders('gemini');
        $tenant = Tenant::factory()->create(['slug' => 'yomar']);
        $user = User::factory()->for($tenant)->create();
        $this->key($user, 'gemini', 'clave-gemini-ocupado-000', ['etiqueta' => 'Ocupado', 'modelo' => 'gemini-ocupado']);
        $this->key($user, 'gemini', 'clave-gemini-libre-00000', ['etiqueta' => 'Libre', 'modelo' => 'gemini-libre']);
        $this->app->bind(AIProviderInterface::class, fn ($app, array $parameters) => $parameters['aiKey']->modelo === 'gemini-ocupado'
            ? self::failing(503)
            : new class(new AssistantMessage('Respondo yo')) extends FakeAIProvider
            {
                public function getModel(): string
                {
                    return 'gemini-libre';
                }
            });
        Passport::actingAs($user);

        $stream = $this->postJson('/api/chat', ['message' => 'Hola', 'conversationId' => null], ['X-Tenant' => 'yomar'])->assertOk()->streamedContent();

        $this->assertStringNotContainsString('event: error', $stream);
        preg_match('/event: done\ndata: (.+)/', $stream, $done);
        $this->assertSame(['gemini-libre', true], [json_decode($done[1], true)['model'], json_decode($done[1], true)['fallback']]);
    }
    public function test_a_rejected_key_is_only_invalid_for_its_owner_and_is_skipped_afterwards(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'yomar']);
        [$ana, $beto] = [User::factory()->for($tenant)->create(), User::factory()->for($tenant)->create()];
        $anaBad = $this->key($ana, 'anthropic', 'rechazada-de-ana-000000');
        $this->key($ana, 'openai', 'buena-de-ana-0000000000');
        $betoKey = $this->key($beto, 'anthropic', 'buena-de-beto-000000000');
        $this->bindProviders([
            'rechazada-de-ana-000000' => self::failing(401),
            'buena-de-ana-0000000000' => new FakeAIProvider(new AssistantMessage('Uno'), new AssistantMessage('Dos')),
            'buena-de-beto-000000000' => new FakeAIProvider,
        ]);
        Passport::actingAs($ana);

        $this->postJson('/api/chat', ['message' => 'Hola', 'conversationId' => null], ['X-Tenant' => 'yomar'])->assertOk()->streamedContent();

        $this->assertTrue($anaBad->refresh()->invalida);
        $this->assertFalse($betoKey->refresh()->invalida);
        $this->built = [];
        $this->postJson('/api/chat', ['message' => 'Otra vez', 'conversationId' => null], ['X-Tenant' => 'yomar'])->assertOk()->streamedContent();
        $this->assertSame(['buena-de-ana-0000000000'], $this->built);
    }
    public function test_without_a_usable_key_the_user_is_asked_to_configure_one(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'yomar']);
        $user = User::factory()->for($tenant)->create();
        $this->key($user, 'anthropic', 'apagada-0000000000000', ['habilitada' => false]);
        $this->key($user, 'openai', 'rechazada-00000000000', ['invalida' => true]);
        // De un proveedor que ya no está habilitado en AGENT_PROVIDERS.
        $this->key($user, 'gemini', 'de-gemini-00000000000');
        Passport::actingAs($user);

        $this->postJson('/api/chat', ['message' => 'Hola', 'conversationId' => null], ['X-Tenant' => 'yomar'])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'NO_AI_CREDENTIALS');
    }
    public function test_the_stages_of_an_approved_plan_also_pass_to_the_next_key(): void
    {
        $this->seed();
        $luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->key($luis, 'anthropic', 'caida-de-luis-000000000');
        $this->key($luis, 'openai', 'buena-de-luis-000000000');
        $plan = ['pipelineId' => 'web-1', 'stages' => [
            ['id' => 'web', 'prompt' => 'Actualiza el formulario', 'agent' => 'coder', 'repository' => 'web', 'dependsOn' => [], 'paths' => ['src/']],
        ]];
        // La cola de los tests es síncrona: la etapa corre al aprobar, antes de que el agente siga.
        $this->bindProviders([
            'caida-de-luis-000000000' => self::failing(529),
            'buena-de-luis-000000000' => new FakeAIProvider(
                new ToolCallMessage(null, [new ToolCall('registrar_plan', 'call-1', $plan)]),
                new AssistantMessage('Formulario actualizado.'),
                new AssistantMessage('Listo.'),
            ),
        ]);
        Passport::actingAs($luis);
        $stream = $this->postJson('/api/chat', ['message' => 'Actualiza la web', 'conversationId' => null], ['X-Tenant' => 'yomar'])->streamedContent();
        preg_match('/event: plan\ndata: \{"id":(\d+)\}/', $stream, $match);

        $this->postJson("/api/plans/{$match[1]}/approve", [], ['X-Tenant' => 'yomar'])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.tasks.0.summary', 'Formulario actualizado.');
        $this->assertSame('completado', ExecutionPlan::withoutTenantScope()->sole()->estado->value);
    }
    /** @param  array<string, AIProviderInterface>  $byKey  el proveedor que responde para cada clave */
    private function bindProviders(array $byKey): void
    {
        $this->app->bind(AIProviderInterface::class, function ($app, array $parameters) use ($byKey) {
            $key = (string) $parameters['aiKey']->clave;
            $this->built[] = $key;

            return $byKey[$key] ?? $this->fail("Se armó un proveedor con una clave inesperada: {$key}");
        });
    }
    /** @param  array<string, mixed>  $attributes */
    private function key(User $user, string $provider, string $key, array $attributes = []): AiKey
    {
        return AiKey::forceCreate(['tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'proveedor' => $provider, 'clave' => $key, ...$attributes]);
    }
    /** Un proveedor que siempre falla con ese estado HTTP, o sin respuesta (null: red caída o timeout). */
    private static function failing(?int $status): FakeAIProvider
    {
        return new class($status) extends FakeAIProvider
        {
            public function __construct(private readonly ?int $status)
            {
                parent::__construct();
            }
            public function chat(Message ...$messages): ProviderResponse
            {
                throw $this->error();
            }
            public function stream(Message ...$messages): Generator
            {
                throw $this->error();
            }
            private function error(): HttpException
            {
                $request = HttpRequest::post('https://proveedor.test/v1/messages');

                return $this->status === null
                    ? HttpException::networkError($request, 'Operation timed out')
                    : HttpException::statusError($request, new HttpResponse($this->status, '{"error":"falla"}'));
            }
        };
    }
    /** Un proveedor que empieza a responder y se corta. */
    private static function failingAfterOneChunk(): FakeAIProvider
    {
        return new class extends FakeAIProvider
        {
            public function stream(Message ...$messages): Generator
            {
                yield new TextChunk('msg-1', 'Primera parte ');
                throw HttpException::statusError(HttpRequest::post('https://proveedor.test/v1/messages'), new HttpResponse(503, '{}'));
            }
        };
    }
}
