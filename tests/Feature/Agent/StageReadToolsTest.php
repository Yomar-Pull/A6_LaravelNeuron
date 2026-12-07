<?php

namespace Tests\Feature\Agent;

use App\Enums\StageStatus;
use App\Models\Agent;
use App\Models\Conversation;
use App\Models\ExecutionStage;
use App\Models\Repository;
use App\Models\StageEvent;
use App\Models\Tenant;
use App\Models\User;
use App\Neuron\RunContext;
use App\Permissions\UserCatalog;
use App\Plans\PlanExecution;
use App\Plans\PlanRegistry;
use App\Plans\PlanValidator;
use Closure;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Tools\ToolCall;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** T16: lo que una etapa puede leer. La etapa tiene `src/`; el repo es una carpeta temporal. */
class StageReadToolsTest extends TestCase
{
    use InteractsWithTenants;

    private Tenant $tenant;

    private User $luis;

    private Conversation $conversation;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->seedAndEnterYomar();
        $this->luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
        $this->giveAiKey($this->luis);
        $this->conversation = Conversation::factory()->for($this->luis)->create();

        $this->base = $this->repositoriesFolder();
        foreach (['repo/src/sub', 'repo/src/.git', 'repo/src/vendor', 'repo/docs', 'fuera'] as $directory) {
            File::makeDirectory("{$this->base}/{$directory}", recursive: true);
        }
        foreach ([
            'repo/src/app.php' => "uno\nBUSCAME aquí\ntres\n", 'repo/src/sub/b.txt' => "buscame también\n", 'repo/src/.env' => 'CLAVE=buscame-secreto',
            'repo/src/.env.example' => "CLAVE=\n", 'repo/src/server.key' => 'buscame-secreto', 'repo/src/.git/config' => 'buscame-secreto', 'repo/src/vendor/v.php' => 'buscame-vendor',
            'repo/src/foto.bin' => "buscame\0binario", 'repo/docs/leeme.md' => 'buscame-docs', 'fuera/secreto.txt' => 'buscame-fuera',
        ] as $file => $content) {
            File::put("{$this->base}/{$file}", $content);
        }
        // Una carpeta vecina con un nombre tan largo como `repo`: cortar por largo no basta para saber que está fuera.
        File::makeDirectory("{$this->base}/otro/src", recursive: true);
        File::put("{$this->base}/otro/src/ajeno.txt", 'buscame-ajeno');
        symlink("{$this->base}/otro/src/ajeno.txt", "{$this->base}/repo/src/vecino.txt");
        symlink("{$this->base}/fuera", "{$this->base}/repo/src/enlace");
        symlink("{$this->base}/fuera/secreto.txt", "{$this->base}/repo/src/enlace.txt");
        symlink("{$this->base}/repo/docs/leeme.md", "{$this->base}/repo/src/docs.md");
        symlink("{$this->base}/repo/src/.env", "{$this->base}/repo/src/inocente.txt");
        symlink("{$this->base}/repo/src/app.php", "{$this->base}/repo/src/alias.php");
        // Enlaces duros: otro nombre del mismo archivo, que realpath() no resuelve.
        link("{$this->base}/fuera/secreto.txt", "{$this->base}/repo/src/duro.txt");
        link("{$this->base}/repo/src/.env", "{$this->base}/repo/src/sub/duro.txt");
        Repository::query()->where('slug', 'api')->update(['ruta_raiz' => "{$this->base}/repo"]);
    }

    #[TestWith(['src/app.php', 'src/app.php'])]
    #[TestWith(['src/alias.php', 'src/app.php'])]
    public function test_a_file_of_the_stage_is_read_also_through_a_link_that_stays_inside(string $asked, string $real): void
    {
        $result = $this->answer(['leer_archivo', ['ruta' => $asked]]);

        $this->assertSame(['ruta' => $real, 'desde' => 1, 'lineas' => 3, 'total' => 3, 'siguiente' => null, 'contenido' => "uno\nBUSCAME aquí\ntres"], $result);
    }

    /** @return array<string, array{string, string}> */
    public static function refused(): array
    {
        return [
            'absoluta' => ['/etc/passwd', 'RUTA_NO_AUTORIZADA'],
            'sale del repositorio' => ['src/../../fuera/secreto.txt', 'RUTA_NO_AUTORIZADA'],
            'fuera de las rutas de la etapa' => ['docs/leeme.md', 'RUTA_NO_AUTORIZADA'],
            'enlace a un archivo de fuera' => ['src/enlace.txt', 'RUTA_NO_AUTORIZADA'],
            'por un enlace a una carpeta de fuera' => ['src/enlace/secreto.txt', 'RUTA_NO_AUTORIZADA'],
            'enlace a otra carpeta del repositorio' => ['src/docs.md', 'RUTA_NO_AUTORIZADA'],
            'enlace a una carpeta vecina' => ['src/vecino.txt', 'RUTA_NO_AUTORIZADA'],
            'contraseñas' => ['src/.env', 'ARCHIVO_PROTEGIDO'],
            'enlace con otro nombre a las contraseñas' => ['src/inocente.txt', 'ARCHIVO_PROTEGIDO'],
            'clave' => ['src/server.key', 'ARCHIVO_PROTEGIDO'],
            'git' => ['src/.git/config', 'ARCHIVO_PROTEGIDO'],
            'enlace duro a un archivo de fuera' => ['src/duro.txt', 'ARCHIVO_PROTEGIDO'],
            'enlace duro a las contraseñas' => ['src/sub/duro.txt', 'ARCHIVO_PROTEGIDO'],
            'no existe' => ['src/nada.txt', 'RUTA_NO_EXISTE'],
            'carpeta' => ['src/sub', 'NO_ES_ARCHIVO'],
            'binario' => ['src/foto.bin', 'ARCHIVO_BINARIO'],
        ];
    }

    #[DataProvider('refused')]
    public function test_what_cannot_be_read_is_refused_without_its_content(string $path, string $code): void
    {
        $model = $this->runStage([['leer_archivo', ['ruta' => $path]]]);

        $this->assertSame($code, self::results($model)[0]['error']['code']);
        $this->assertStringNotContainsStringIgnoringCase('buscame', json_encode(self::results($model)));
    }

    /** @return array<string, array{string, array<string, mixed>, string}> */
    public static function invalid(): array
    {
        return [
            'texto de una letra' => ['buscar_texto', ['texto' => 'b'], 'TEXTO_INVALIDO'],
            'texto de más de 200 letras' => ['buscar_texto', ['texto' => str_repeat('b', 201)], 'TEXTO_INVALIDO'],
            'un archivo donde va una carpeta' => ['listar_archivos', ['ruta' => 'src/app.php'], 'NO_ES_CARPETA'],
        ];
    }

    /** @param  array<string, mixed>  $inputs */
    #[DataProvider('invalid')]
    public function test_a_request_with_invalid_data_is_refused_and_the_stage_goes_on(string $tool, array $inputs, string $code): void
    {
        $model = $this->runStage([[$tool, $inputs]]);

        $this->assertSame($code, self::results($model)[0]['error']['code']);
        $this->assertSame(StageStatus::Completed, ExecutionStage::query()->sole()->estado);
    }

    /** @param  array<string, mixed>  $inputs */
    #[TestWith(['leer_archivo', [], 'Parameter "ruta" is required.'])]
    #[TestWith(['leer_archivo', ['ruta' => 'src/app.php', 'desde' => 'dos'], 'Parameter "desde" must be of type integer, string given.'])]
    #[TestWith(['buscar_texto', ['texto' => ['buscame']], 'Parameter "texto" must be of type string, array given.'])]
    public function test_a_missing_or_mistyped_input_goes_back_to_the_model_and_the_stage_goes_on(string $tool, array $inputs, string $message): void
    {
        $model = $this->runStage([[$tool, $inputs]]);

        $this->assertSame($message, self::resultTexts($model)[0]);
        $this->assertSame(StageStatus::Completed, ExecutionStage::query()->sole()->estado);
    }

    public function test_a_first_line_before_the_file_reads_from_the_start_and_one_after_it_reads_nothing(): void
    {
        $results = self::results($this->runStage([['leer_archivo', ['ruta' => 'src/app.php', 'desde' => 0]], ['leer_archivo', ['ruta' => 'src/app.php', 'desde' => 9]]]));

        $this->assertSame([1, "uno\nBUSCAME aquí\ntres"], [$results[0]['desde'], $results[0]['contenido']]);
        $this->assertSame([0, 3, null, ''], [$results[1]['lineas'], $results[1]['total'], $results[1]['siguiente'], $results[1]['contenido']]);
    }

    public function test_after_a_refused_path_the_corrected_one_is_read(): void
    {
        $model = $this->runStage([['leer_archivo', ['ruta' => 'docs/leeme.md']], ['leer_archivo', ['ruta' => 'src/app.php']]]);

        $results = self::results($model);
        $this->assertSame(['RUTA_NO_AUTORIZADA', "uno\nBUSCAME aquí\ntres"], [$results[0]['error']['code'], $results[1]['contenido']]);
        $this->assertSame(StageStatus::Completed, ExecutionStage::query()->sole()->estado);
    }

    public function test_a_long_file_is_read_in_parts_and_a_huge_one_is_refused(): void
    {
        config(['agent.read.file' => ['fileBytes' => 40, 'outputBytes' => 30_000, 'lines' => 2]]);
        File::put("{$this->base}/repo/src/largo.txt", "a\nb\nc\n");
        File::put("{$this->base}/repo/src/enorme.txt", str_repeat('x', 41));

        $results = self::results($this->runStage([['leer_archivo', ['ruta' => 'src/largo.txt']], ['leer_archivo', ['ruta' => 'src/largo.txt', 'desde' => 3]], ['leer_archivo', ['ruta' => 'src/enorme.txt']]]));

        $this->assertSame(["a\nb", 3, 'c', null, 'ARCHIVO_MUY_GRANDE'], [$results[0]['contenido'], $results[0]['siguiente'], $results[1]['contenido'], $results[1]['siguiente'], $results[2]['error']['code']]);
    }

    public function test_a_list_hides_protected_files_and_links_that_lead_outside(): void
    {
        $this->assertSame(
            ['entradas' => ['src/.env.example', 'src/alias.php', 'src/app.php', 'src/foto.bin', 'src/sub/', 'src/vendor/'], 'recortado' => false],
            $this->answer(['listar_archivos', ['ruta' => 'src']]),
        );
    }

    public function test_without_a_folder_only_those_of_the_stage_are_listed_and_others_are_refused(): void
    {
        $results = self::results($this->runStage([['listar_archivos', []], ['listar_archivos', ['ruta' => 'docs']]]));

        $this->assertSame([['src/'], 'RUTA_NO_AUTORIZADA'], [$results[0]['entradas'], $results[1]['error']['code']]);
    }

    public function test_a_search_finds_only_text_the_stage_may_read(): void
    {
        $found = $this->answer(['buscar_texto', ['texto' => 'buscame']]);

        $this->assertFalse($found['recortado']);
        $this->assertEqualsCanonicalizing([['ruta' => 'src/app.php', 'linea' => 2, 'texto' => 'BUSCAME aquí'], ['ruta' => 'src/sub/b.txt', 'linea' => 1, 'texto' => 'buscame también']], $found['resultados']);
    }

    public function test_a_search_in_a_hard_link_is_refused(): void
    {
        $this->assertSame('ARCHIVO_PROTEGIDO', $this->answer(['buscar_texto', ['texto' => 'buscame', 'ruta' => 'src/duro.txt']])['error']['code']);
    }

    public function test_a_stage_path_that_is_a_hard_link_is_neither_listed_nor_searched(): void
    {
        $results = self::results($this->runStage([['listar_archivos', []], ['buscar_texto', ['texto' => 'buscame']]], paths: ['src/duro.txt']));

        $this->assertSame([[], []], [$results[0]['entradas'], $results[1]['resultados']]);
    }

    public function test_a_search_stops_at_its_limit_and_refuses_folders_outside_the_stage(): void
    {
        config(['agent.read.search.matches' => 1]);

        $results = self::results($this->runStage([['buscar_texto', ['texto' => 'buscame']], ['buscar_texto', ['texto' => 'buscame', 'ruta' => 'docs']]]));

        $this->assertSame([1, true, 'RUTA_NO_AUTORIZADA'], [count($results[0]['resultados']), $results[0]['recortado'], $results[1]['error']['code']]);
    }

    #[TestWith(['leer_archivo', ['ruta' => 'src/app.php']])]
    #[TestWith(['listar_archivos', ['ruta' => 'src']])]
    #[TestWith(['buscar_texto', ['texto' => 'buscame']])]
    public function test_a_permission_revoked_once_the_stage_started_stops_it_before_reading(string $tool, array $inputs): void
    {
        $model = $this->runStage([[$tool, $inputs]], fn () => StageEvent::created(function (StageEvent $event) {
            if ($event->tipo === 'phase') {
                Agent::query()->where('slug', 'coder')->sole()->roles()->detach();
            }
        }));

        $this->assertSame(StageStatus::Failed, ExecutionStage::query()->sole()->estado);
        $model->assertCallCount(1);
    }

    public function test_the_content_is_never_logged_nor_saved_as_activity(): void
    {
        $logged = '';
        Log::listen(function ($message) use (&$logged) {
            $logged .= json_encode([$message->message, $message->context]);
        });

        $this->runStage([['leer_archivo', ['ruta' => 'src/app.php']]]);

        $this->assertStringContainsString('Lectura de etapa', $logged);
        $this->assertStringNotContainsString('BUSCAME', $logged.StageEvent::query()->get()->toJson());
        $this->assertSame(['message' => 'src/app.php', 'ok' => true], StageEvent::query()->where('tipo', 'tool')->sole()->detalle);
    }

    public function test_without_the_repository_folder_the_stage_fails_without_reading(): void
    {
        Repository::query()->where('slug', 'api')->update(['ruta_raiz' => "{$this->base}/no-existe"]);

        $model = $this->runStage([['leer_archivo', ['ruta' => 'src/app.php']]]);

        $stage = ExecutionStage::query()->sole();
        $this->assertSame([StageStatus::Failed, 'No se pudo hacer: la carpeta del repositorio no está en este servidor.'], [$stage->estado, $stage->error]);
        $model->assertCallCount(1);
    }

    /** Horizon ve los repositorios de todas las empresas: el de la etapa tiene que estar en la carpeta de la suya. */
    #[TestWith(['el repositorio de otra empresa'])]
    #[TestWith(['un enlace en la carpeta de yomar que lleva a otra empresa'])]
    #[TestWith(['una carpeta fuera de la de repositorios'])]
    public function test_a_repository_folder_outside_the_one_of_its_company_is_not_read(string $case): void
    {
        $other = $this->repositoriesFolder('otro-tenant');
        File::makeDirectory("{$other}/src");
        File::put("{$other}/src/app.php", 'de-otra-empresa');
        $root = match ($case) {
            'el repositorio de otra empresa' => $other,
            'un enlace en la carpeta de yomar que lleva a otra empresa' => "{$this->base}/ajeno",
            'una carpeta fuera de la de repositorios' => base_path(),
        };
        symlink($other, "{$this->base}/ajeno");
        Repository::query()->where('slug', 'api')->update(['ruta_raiz' => $root]);

        $model = $this->runStage([['leer_archivo', ['ruta' => 'src/app.php']]]);

        $stage = ExecutionStage::query()->sole();
        $this->assertSame([StageStatus::Failed, 'No se pudo hacer: la carpeta del repositorio no está en este servidor.'], [$stage->estado, $stage->error]);
        $this->assertStringNotContainsString('de-otra-empresa', StageEvent::query()->get()->toJson());
        $model->assertCallCount(1);
    }

    /** @param  array{string, array<string, mixed>}  $call  @return array<string, mixed> */
    private function answer(array $call): array
    {
        return self::results($this->runStage([$call]))[0];
    }

    /** @param  list<array{string, array<string, mixed>}>  $calls  @param  list<string>  $paths */
    private function runStage(array $calls, ?Closure $afterApproval = null, array $paths = ['src/']): FakeAIProvider
    {
        $model = $this->fakeModel(...array_map(fn (array $call, int $i) => new ToolCallMessage(null, [new ToolCall($call[0], "c{$i}", $call[1])]), $calls, array_keys($calls)), ...[new AssistantMessage('Listo')]);
        $plan = ['pipelineId' => 'lectura', 'stages' => [['id' => 'api', 'prompt' => 'Lee', 'agent' => 'coder', 'repository' => 'api', 'access' => 'leer', 'dependsOn' => [], 'paths' => $paths]]];
        $context = RunContext::for($this->conversation);
        $validation = app(PlanValidator::class)->validate($plan, app(UserCatalog::class)->for($context->userId));
        if ($afterApproval !== null) {
            $afterApproval();
        }
        app(PlanExecution::class)->start(app(PlanRegistry::class)->register($plan, $validation, $context));

        return $model;
    }

    /** @return list<array<string, mixed>> */
    private static function results(FakeAIProvider $model): array
    {
        return array_map(fn (string $text) => json_decode($text, true, flags: JSON_THROW_ON_ERROR), self::resultTexts($model));
    }

    /** @return list<string> el texto que recibió el modelo de cada llamada a la herramienta, en orden */
    private static function resultTexts(FakeAIProvider $model): array
    {
        $messages = array_filter($model->getRecorded()[array_key_last($model->getRecorded())]->messages, fn ($message) => $message instanceof ToolResultMessage);

        return array_values(array_map(fn (ToolResultMessage $message) => (string) $message->getToolCalls()[0]->getResult(), $messages));
    }
}
