<?php

namespace Tests\Feature\Agent;

use App\Models\AiKey;
use App\Models\ExecutionPlan;
use App\Models\StageEvent;
use App\Models\Tenant;
use App\Models\User;
use App\Neuron\Exceptions\ConversationError;
use App\Neuron\Providers\KeyRouter;
use App\Neuron\Providers\KeySwitchChunk;
use Closure;
use Generator;
use Illuminate\Support\Facades\Cache;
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
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * T03: el agente prueba las claves del usuario en orden y pasa a la siguiente si un proveedor falla.
 * Nunca usa la clave de otro usuario ni de otro tenant, y una clave rechazada (401/403) se marca
 * inválida solo para su dueño.
 */
class KeyRouterTest extends TestCase
{
    use InteractsWithTenants;
    /** @var list<string> las claves con las que se armó un proveedor, en orden */
    private array $built = [];
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndEnterYomar();
        $this->enableProviders('openai');
    }
    #[TestWith([503])]
    #[TestWith([529])]
    #[TestWith([429])]
    #[TestWith([null])]
    public function test_a_provider_down_or_overloaded_passes_to_the_next_key(?int $status): void
    {
        $rejected = [];
        $fallback = self::router([1 => self::failing($status), 2 => new FakeAIProvider(new AssistantMessage('Respondió la segunda'))], function (int $id) use (&$rejected) {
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
        $fallback = self::router([7 => self::failing($status), 8 => new FakeAIProvider(new AssistantMessage('Respondió la segunda'))], function (int $id) use (&$rejected) {
            $rejected[] = $id;
        });

        $this->assertSame('Respondió la segunda', $fallback->chat(new UserMessage('Hola'))->message()->getContent());
        $this->assertSame([7], $rejected);
    }
    public function test_a_bad_request_is_not_retried_with_another_key(): void
    {
        $second = new FakeAIProvider(new AssistantMessage('no debería llegar'));
        $fallback = self::router([1 => self::failing(400), 2 => $second]);

        $this->expectException(HttpException::class);
        try {
            $fallback->chat(new UserMessage('Hola'));
        } finally {
            $second->assertNothingSent();
        }
    }
    /** El historial lo empezó otro proveedor (sus llamadas a herramientas no traen la firma de Gemini). */
    public function test_a_history_gemini_refuses_passes_to_the_next_key_without_pausing_the_first(): void
    {
        $gemini = self::failing(400, '{"error":{"code":400,"message":"Function call is missing a thought_signature in functionCall parts."}}');
        $fallback = self::router([1 => $gemini, 2 => new FakeAIProvider(new AssistantMessage('Respondió la segunda'))]);

        $this->assertSame('Respondió la segunda', $fallback->chat(new UserMessage('Hola'))->message()->getContent());
        // La clave está bien: con un historial suyo, o en otra conversación, se sigue probando primero.
        $this->assertFalse(Cache::has('ia:clave-en-pausa:1'));
    }
    public function test_when_every_key_fails_the_last_error_is_raised(): void
    {
        $fallback = self::router([1 => self::failing(503), 2 => self::failing(502)]);

        $this->expectExceptionMessage('HTTP 502');
        $fallback->chat(new UserMessage('Hola'));
    }
    public function test_the_stream_passes_to_the_next_key_only_before_sending_anything(): void
    {
        $before = self::router([1 => self::failing(503), 2 => new FakeAIProvider(new AssistantMessage('Hola'))]);
        $chunks = $before->stream(new UserMessage('Hola'));
        $received = iterator_to_array($chunks, false);
        // El cambio de clave se avisa antes de la respuesta.
        $this->assertInstanceOf(KeySwitchChunk::class, array_shift($received));
        $text = implode('', array_map(fn (TextChunk $chunk) => $chunk->content, $received));
        $this->assertSame('Hola', $text);
        $this->assertSame('Hola', $chunks->getReturn()->message()->getContent());

        $second = new FakeAIProvider(new AssistantMessage('no debería llegar'));
        // Otras claves: la 1 quedó en pausa al fallar arriba.
        $after = self::router([3 => self::failingAfterOneChunk(), 4 => $second]);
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
    /**
     * Una clave que falló, antes de responder o a mitad de respuesta, queda en pausa: la llamada siguiente
     * (otro paso de la etapa, su reintento o el próximo mensaje) empieza por la que responde. Pasada la
     * pausa, vuelve a ser la primera.
     */
    #[TestWith(['antes'])]
    #[TestWith(['a mitad'])]
    public function test_a_key_that_failed_is_tried_last_for_a_while(string $when): void
    {
        $failed = self::router([1 => $when === 'antes' ? self::failing(429) : self::failingAfterOneChunk(), 2 => new FakeAIProvider(new AssistantMessage('Hola'))]);
        try {
            iterator_to_array($failed->stream(new UserMessage('Hola')), false);
        } catch (HttpException) {
            // A mitad de respuesta el error llega al cliente: ya recibió parte.
        }

        $first = new FakeAIProvider(new AssistantMessage('Respondió la primera'));
        $next = self::router([1 => $first, 2 => new FakeAIProvider(new AssistantMessage('Respondió la segunda'))]);
        $this->assertSame('Respondió la segunda', $next->chat(new UserMessage('Hola'))->message()->getContent());
        $first->assertNothingSent();

        $this->travel(config('agent.key_pause_seconds') + 1)->seconds();
        $this->assertSame('Respondió la primera', $next->chat(new UserMessage('Hola'))->message()->getContent());
    }
    public function test_a_reply_already_stopped_does_not_call_any_key(): void
    {
        $provider = new FakeAIProvider(new AssistantMessage('no debería llegar'));
        $router = (new KeyRouter(fn () => null, fn () => true))->addProvider('1', $provider)->setFallbackOrder('1');

        foreach (['chat', 'stream'] as $method) {
            try {
                $router->{$method}(new UserMessage('Hola'));
                $this->fail('La llamada debía detenerse.');
            } catch (ConversationError $stopped) {
                $this->assertSame('Respuesta detenida.', $stopped->getMessage());
            }
        }
        $provider->assertNothingSent();
    }

    public function test_the_tools_and_instructions_reach_the_key_that_answers(): void
    {
        $second = new FakeAIProvider(new AssistantMessage('Hola'));
        $fallback = self::router([1 => self::failing(503), 2 => $second]);

        $fallback->systemPrompt('Eres el orquestador')->chat(new UserMessage('Hola'));

        $second->assertSystemPrompt('Eres el orquestador');
    }
    public function test_each_user_only_ever_uses_their_own_keys_across_tenants(): void
    {
        $tenants = ['ana' => 'yomar', 'beto' => 'yomar', 'carla' => 'otro-tenant'];
        $users = [];
        $providers = [];
        foreach ($tenants as $name => $tenant) {
            $this->enterTenant(Tenant::query()->findOrFail($tenant));
            $users[$name] = $user = User::factory()->create();
            // La primera clave de cada uno está caída; la segunda responde con su nombre.
            $this->key($user, 'anthropic', "falla-{$name}-0000000000");
            $this->key($user, 'openai', "ok-{$name}-00000000000000");
            $providers["falla-{$name}-0000000000"] = self::failing(503);
            $providers["ok-{$name}-00000000000000"] = new FakeAIProvider(new AssistantMessage("Hola {$name}"));
        }
        $this->bindProviders($providers);

        foreach ($users as $name => $user) {
            $this->built = [];
            $this->enterTenant(Tenant::query()->findOrFail($tenants[$name]));
            Passport::actingAs($user);
            $stream = $this->postJson('/api/chat', ['message' => 'Hola', 'conversationId' => null])->assertOk()->streamedContent();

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
        $user = User::factory()->create();
        $this->key($user, 'gemini', 'clave-gemini-ocupado-000', ['etiqueta' => 'Ocupado', 'modelo' => 'gemini-ocupado']);
        $this->key($user, 'gemini', 'clave-gemini-libre-00000', ['etiqueta' => 'Libre', 'modelo' => 'gemini-libre']);
        $this->fakeProviders(fn (AiKey $key) => $key->modelo === 'gemini-ocupado'
            ? self::failing(503)
            : new class(new AssistantMessage('Respondo yo')) extends FakeAIProvider
            {
                public function getModel(): string
                {
                    return 'gemini-libre';
                }
            });
        Passport::actingAs($user);

        $stream = $this->postJson('/api/chat', ['message' => 'Hola', 'conversationId' => null])->assertOk()->streamedContent();

        $this->assertStringNotContainsString('event: error', $stream);
        preg_match('/event: done\ndata: (.+)/', $stream, $done);
        $this->assertSame(['gemini-libre', true], [json_decode($done[1], true)['model'], json_decode($done[1], true)['fallback']]);
    }
    public function test_a_rejected_key_is_only_invalid_for_its_owner_and_is_skipped_afterwards(): void
    {
        [$ana, $beto] = [User::factory()->create(), User::factory()->create()];
        $anaBad = $this->key($ana, 'anthropic', 'rechazada-de-ana-000000');
        $this->key($ana, 'openai', 'buena-de-ana-0000000000');
        $betoKey = $this->key($beto, 'anthropic', 'buena-de-beto-000000000');
        $this->bindProviders([
            'rechazada-de-ana-000000' => self::failing(401),
            'buena-de-ana-0000000000' => new FakeAIProvider(new AssistantMessage('Uno'), new AssistantMessage('Dos')),
            'buena-de-beto-000000000' => new FakeAIProvider,
        ]);
        Passport::actingAs($ana);

        $this->postJson('/api/chat', ['message' => 'Hola', 'conversationId' => null])->assertOk()->streamedContent();

        $this->assertTrue($anaBad->refresh()->invalida);
        $this->assertFalse($betoKey->refresh()->invalida);
        $this->built = [];
        $this->postJson('/api/chat', ['message' => 'Otra vez', 'conversationId' => null])->assertOk()->streamedContent();
        $this->assertSame(['buena-de-ana-0000000000'], $this->built);
    }
    public function test_without_a_usable_key_the_user_is_asked_to_configure_one(): void
    {
        $user = User::factory()->create();
        $this->key($user, 'anthropic', 'apagada-0000000000000', ['habilitada' => false]);
        $this->key($user, 'openai', 'rechazada-00000000000', ['invalida' => true]);
        // De un proveedor que ya no está habilitado en AGENT_PROVIDERS.
        $this->key($user, 'gemini', 'de-gemini-00000000000');
        Passport::actingAs($user);

        $this->postJson('/api/chat', ['message' => 'Hola', 'conversationId' => null])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'NO_AI_CREDENTIALS');
    }
    public function test_the_stages_of_an_approved_plan_also_pass_to_the_next_key(): void
    {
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
        $stream = $this->postJson('/api/chat', ['message' => 'Actualiza la web', 'conversationId' => null])->streamedContent();
        preg_match('/event: plan\ndata: \{"id":(\d+)\}/', $stream, $match);

        $this->postJson("/api/plans/{$match[1]}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.tasks.0.summary', 'Formulario actualizado.');
        $this->assertSame('completado', ExecutionPlan::query()->sole()->estado->value);
        // La etapa deja dicho qué modelo respondió en lugar de la primera clave.
        $this->assertSame(['model' => 'fake'], StageEvent::query()->where('tipo', 'key_switch')->value('detalle'));
    }
    /** @param  array<string, AIProviderInterface>  $byKey  el proveedor que responde para cada clave */
    private function bindProviders(array $byKey): void
    {
        $this->fakeProviders(function (AiKey $aiKey) use ($byKey) {
            $key = (string) $aiKey->clave;
            $this->built[] = $key;

            return $byKey[$key] ?? $this->fail("Se armó un proveedor con una clave inesperada: {$key}");
        });
    }
    /** @param  array<string, mixed>  $attributes */
    private function key(User $user, string $provider, string $key, array $attributes = []): AiKey
    {
        return AiKey::forceCreate(['user_id' => $user->id, 'proveedor' => $provider, 'clave' => $key, ...$attributes]);
    }
    /** @param  array<int, AIProviderInterface>  $providers  id de la clave => su proveedor, en orden */
    private static function router(array $providers, ?Closure $rejected = null): KeyRouter
    {
        $router = new KeyRouter($rejected ?? fn () => null);
        foreach ($providers as $keyId => $provider) {
            $router->addProvider((string) $keyId, $provider);
        }

        return $router->setFallbackOrder(...array_keys($providers));
    }
    /** Un proveedor que siempre falla con ese estado HTTP, o sin respuesta (null: red caída o timeout). */
    private static function failing(?int $status, string $body = '{"error":"falla"}'): FakeAIProvider
    {
        return new class($status, $body) extends FakeAIProvider
        {
            public function __construct(private readonly ?int $status, private readonly string $body)
            {
                parent::__construct();
            }
            public function chat(Message ...$messages): ProviderResponse
            {
                throw $this->error();
            }
            public function stream(Message ...$messages): Generator
            {
                // Con yield, como los proveedores reales: la llamada sale al empezar a recorrerlo.
                yield from throw $this->error();
            }
            private function error(): HttpException
            {
                $request = HttpRequest::post('https://proveedor.test/v1/messages');

                return $this->status === null
                    ? HttpException::networkError($request, 'Operation timed out')
                    : HttpException::statusError($request, new HttpResponse($this->status, $this->body));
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
