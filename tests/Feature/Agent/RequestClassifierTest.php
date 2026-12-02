<?php

namespace Tests\Feature\Agent;

use App\Models\AiKey;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Agent\AgentTurnFailed;
use App\Services\Agent\ConversationTurn;
use App\Services\Agent\TurnResult;
use Generator;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Testing\RequestRecord;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Tools\ToolInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** El clasificador decide qué herramientas recibe el agente principal, y nunca deja al usuario sin respuesta. */
class RequestClassifierTest extends TestCase
{
    use InteractsWithTenants;

    private const MEMORY_TOOLS = ['guardar_memoria', 'buscar_memoria', 'leer_memoria'];

    private const ALL_TOOLS = ['registrar_plan', ...self::MEMORY_TOOLS];

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndEnterYomar();
        config(['agent.helpers.classifier.enabled' => true]);
        $luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->giveAiKey($luis);
        $this->conversation = Conversation::factory()->for($luis)->create();
    }

    /** @param  list<string>  $tools */
    #[DataProvider('answers')]
    public function test_the_label_decides_the_tools_of_the_main_agent(string $label, array $tools): void
    {
        $model = $this->fakeModel(new AssistantMessage($label), new AssistantMessage('Listo'));

        $result = $this->send('Hola');

        $this->assertSame('Listo', $result->answer);
        [$helper, $main] = $model->getRecorded();
        $this->assertSame([], $helper->tools);
        $this->assertSame($tools, self::tools($main));
        $this->assertSame(in_array('registrar_plan', $tools, true), str_contains((string) $main->systemPrompt?->getContent(), '## Descomposición y asignación'));
        $this->assertStringContainsString('## Memoria del usuario', (string) $main->systemPrompt?->getContent());
    }

    /** @return array<string, array{string, list<string>}> */
    public static function answers(): array
    {
        return [
            'question' => ['consulta', self::MEMORY_TOOLS],
            'memory' => ['memoria', self::MEMORY_TOOLS],
            'plan' => ['plan', self::ALL_TOOLS],
            'unsure' => ['duda', self::ALL_TOOLS],
            'with decoration' => ["<thinking>es plan</thinking>\n`Consulta`.", self::MEMORY_TOOLS],
            'something else' => ['Creo que es una consulta', self::ALL_TOOLS],
            'nothing' => ['', self::ALL_TOOLS],
        ];
    }

    public function test_a_failed_classifier_does_not_fail_the_chat(): void
    {
        $model = $this->fakeModel();
        $calls = 0;
        $broken = $this->createStub(AIProviderInterface::class);
        $broken->method('chat')->willThrowException(new RuntimeException('caído'));
        $broken->method('setHttpClient')->willReturnSelf();
        $broken->method('systemPrompt')->willReturnSelf();
        $broken->method('setTools')->willReturnSelf();
        // El agente principal se arma primero; después, el clasificador.
        $this->app->bind(AIProviderInterface::class, function () use (&$calls, $model, $broken) {
            return $calls++ === 0 ? $model : $broken;
        });
        $model->addResponses(new AssistantMessage('Sigo aquí'));

        $result = $this->send('Hola');

        $this->assertSame('Sigo aquí', $result->answer);
        $this->assertSame(2, $calls);
        $this->assertSame(self::ALL_TOOLS, self::tools($model->getRecorded()[0]));
    }

    public function test_the_classifier_reads_the_previous_answer_as_data(): void
    {
        $model = $this->fakeModel(
            new AssistantMessage('consulta'), new AssistantMessage('¿Quieres que prepare el plan?'),
            new AssistantMessage('plan'), new AssistantMessage('Lo preparo'),
        );

        $this->send('Hola');
        $this->send('Sí "}');

        $request = json_decode((string) $model->getRecorded()[2]->messages[0]->getContent(), true);
        $this->assertSame(['respuesta_anterior' => '¿Quieres que prepare el plan?', 'mensaje' => 'Sí "}'], $request);
    }

    public function test_a_message_too_long_to_read_is_not_classified(): void
    {
        $model = $this->fakeModel(new AssistantMessage('Listo'));

        $this->send(str_repeat('a', 4001));

        $model->assertCallCount(1);
        $this->assertSame(self::ALL_TOOLS, self::tools($model->getRecorded()[0]));
    }

    public function test_answering_a_waiting_plan_is_not_classified(): void
    {
        $model = $this->fakeModel(new AssistantMessage('plan'), $this->plan(), new AssistantMessage('Lo replanteo'));
        $this->assertCount(1, $this->send('Agrega el CRUD')->pendingApprovals);

        $this->send('Mejor sin pruebas');

        $this->assertCount(3, $model->getRecorded());
        $this->assertSame(self::ALL_TOOLS, self::tools($model->getRecorded()[2]));
    }

    public function test_a_turn_classified_as_a_question_cannot_propose_a_plan(): void
    {
        $model = $this->fakeModel(new AssistantMessage('consulta'), $this->plan(), new AssistantMessage('No pude'));

        $result = $this->send('¿Qué es un CRUD?');

        $this->assertSame([], $result->pendingApprovals);
        $answered = last(last($model->getRecorded())->messages);
        $this->assertInstanceOf(ToolResultMessage::class, $answered);
    }

    public function test_a_resumed_turn_has_every_tool(): void
    {
        $model = $this->fakeModel(new AssistantMessage('consulta'));
        try {
            $this->send('Hola');
            $this->fail('El modelo no tenía respuesta.');
        } catch (AgentTurnFailed) {
        }
        $model->addResponses(new AssistantMessage('Continúo'));

        $this->assertSame('Continúo', self::finish(app(ConversationTurn::class)->resume($this->conversation))->answer);
        $this->assertSame(self::ALL_TOOLS, self::tools(last($model->getRecorded())));
    }

    public function test_the_classifier_can_be_turned_off(): void
    {
        config(['agent.helpers.classifier.enabled' => false]);
        $model = $this->fakeModel(new AssistantMessage('Listo'));

        $this->send('Hola');

        $model->assertCallCount(1);
    }

    public function test_the_helper_only_uses_the_keys_of_the_owner(): void
    {
        $demo = User::query()->where('email', 'demo@example.com')->firstOrFail();
        $this->giveAiKey($demo, 'clave-de-prueba-de-otro-usuario');
        $model = new FakeAIProvider(new AssistantMessage('consulta'), new AssistantMessage('Listo'));
        $owners = [];
        $this->app->bind(AIProviderInterface::class, function ($app, array $parameters) use (&$owners, $model) {
            /** @var AiKey $key */
            $key = $parameters['aiKey'];
            $owners[] = $key->user_id;

            return $model;
        });

        $this->send('Hola');

        $this->assertSame([$this->conversation->user_id, $this->conversation->user_id], $owners);
    }

    private function plan(): ToolCallMessage
    {
        return new ToolCallMessage(null, [new ToolCall('registrar_plan', 'call-1', [
            'pipelineId' => 'web-1', 'stages' => [
                ['id' => 'web', 'prompt' => 'Actualiza el formulario', 'agent' => 'coder', 'repository' => 'web', 'dependsOn' => [], 'paths' => ['src/']],
            ],
        ])]);
    }

    private function send(string $message): TurnResult
    {
        return self::finish(app(ConversationTurn::class)->stream($this->conversation, $message));
    }

    private static function finish(Generator $turn): TurnResult
    {
        foreach ($turn as $_) {
        }

        return $turn->getReturn();
    }

    /** @return list<string> */
    private static function tools(RequestRecord $request): array
    {
        return array_values(array_map(fn (ToolInterface $tool) => $tool->getName(), $request->tools));
    }
}
