<?php

namespace Tests\Feature\Plans;

use App\Permissions\Catalog;
use App\Permissions\PermissionCatalog;
use App\Plans\Exceptions\PlanRejected;
use App\Plans\PlanValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * T04 (cierra T02): un plan se acepta solo si su estructura es válida y cada etapa usa un agente y un
 * repositorio del usuario con rutas relativas y concretas. Portado de backend_orquestador.
 */
class PlanValidatorTest extends TestCase
{
    private PlanValidator $validator;

    private Catalog $catalog;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new PlanValidator(config('agent.plan_tool'));
        // Como luis en el seeder: coder del rol; api del rol y web directo.
        $this->catalog = new Catalog(['coder' => 'Implementa cambios'], array_fill_keys(['api', 'web'], ['permissions' => array_keys(PermissionCatalog::PERMISSIONS), 'agents' => ['coder']]));
    }

    public function test_a_plan_within_the_permissions_is_accepted_with_parallel_and_dependent_stages(): void
    {
        $validation = $this->validator->validate($this->plan([
            $this->stage('api'),
            $this->stage('web', repository: 'web'),
            $this->stage('integrar', dependsOn: ['api', 'web'], paths: ['docs/integracion.md']),
        ]), $this->catalog);

        $this->assertTrue($validation['aprobado']);
        $this->assertSame(['api', 'web', 'integrar'], array_column($validation['etapas'], 'etapaId'));
    }

    /** @return iterable<string, array{list<array<string, mixed>>, string}> */
    public static function brokenStructures(): iterable
    {
        yield 'depende de una etapa que no existe' => [[['id' => 'a', 'dependsOn' => ['ausente']]], 'DEPENDENCIA_INEXISTENTE'];
        yield 'depende de sí misma' => [[['id' => 'a', 'dependsOn' => ['a']]], 'DEPENDENCIA_PROPIA'];
        yield 'ciclo' => [[['id' => 'a', 'dependsOn' => ['b']], ['id' => 'b', 'dependsOn' => ['a']]], 'DEPENDENCIAS_CICLICAS'];
        yield 'etapa repetida' => [[['id' => 'a'], ['id' => 'a']], 'ETAPA_DUPLICADA'];
    }

    /** @param  list<array<string, mixed>>  $stages */
    #[DataProvider('brokenStructures')]
    public function test_a_broken_structure_is_rejected(array $stages, string $code): void
    {
        $this->assertRejected($code, $this->plan(array_map(fn (array $s) => $this->stage($s['id'], dependsOn: $s['dependsOn'] ?? []), $stages)));
    }

    public function test_a_plan_out_of_the_schema_is_rejected_before_anything_else(): void
    {
        $stage = $this->stage('a');
        unset($stage['paths']);

        $this->assertRejected('FORMATO_INVALIDO', $this->plan([$stage]));
    }

    public function test_a_mixed_plan_is_rejected_with_the_reasons_of_each_stage_and_the_corrected_one_passes(): void
    {
        $rejection = $this->assertRejected('PERMISOS_PLAN_RECHAZADOS', $this->plan([
            $this->stage('ok'),
            $this->stage('mal', agent: 'revisor', repository: 'inventado'),
        ]));

        [$ok, $bad] = $rejection->details['etapas'];
        $this->assertTrue($ok['aprobado']);
        $this->assertSame(['AGENTE_NO_AUTORIZADO', 'DESTINO_NO_AUTORIZADO'], array_column($bad['motivos'], 'codigo'));

        $this->assertTrue($this->validator->validate($this->plan([$this->stage('ok'), $this->stage('bien', repository: 'web')]), $this->catalog)['aprobado']);
    }

    /** @return iterable<string, array{string}> */
    public static function unsafePaths(): iterable
    {
        foreach (['../docs/a', 'docs/../../a', '/docs/a', 'C:/docs/a', 'docs\\a', 'docs/*', '.', './', "docs/\0a"] as $path) {
            yield json_encode($path) => [$path];
        }
    }

    #[DataProvider('unsafePaths')]
    public function test_a_path_that_is_not_relative_and_concrete_is_rejected(string $path): void
    {
        $rejection = $this->assertRejected('PERMISOS_PLAN_RECHAZADOS', $this->plan([$this->stage('a', paths: [$path])]));

        $this->assertSame('RUTA_NO_AUTORIZADA', $rejection->details['etapas'][0]['motivos'][0]['codigo']);
    }

    /** @return iterable<string, array{string}> */
    public static function protectedPaths(): iterable
    {
        foreach (['.git/', '.git/HEAD', 'config/.env', 'certs/server.key'] as $path) {
            yield $path => [$path];
        }
    }

    #[DataProvider('protectedPaths')]
    public function test_a_path_no_stage_can_read_is_rejected_before_asking_for_approval(string $path): void
    {
        $rejection = $this->assertRejected('PERMISOS_PLAN_RECHAZADOS', $this->plan([$this->stage('a', paths: [$path])]));

        $reason = $rejection->details['etapas'][0]['motivos'][0];
        $this->assertSame('RUTA_NO_AUTORIZADA', $reason['codigo']);
        $this->assertStringContainsString('protegidos', $reason['mensaje']);
    }

    public function test_any_concrete_path_of_an_assigned_repository_is_accepted(): void
    {
        $plan = $this->plan([$this->stage('a', paths: ['src/', 'app/Http/Kernel.php', './docs//guia.md', '.env.example'])]);

        $this->assertTrue($this->validator->validate($plan, $this->catalog)['aprobado']);
    }

    private function assertRejected(string $code, array $plan): PlanRejected
    {
        try {
            $this->validator->validate($plan, $this->catalog);
        } catch (PlanRejected $rejection) {
            $this->assertSame($code, $rejection->errorCode);

            return $rejection;
        }

        $this->fail("Se esperaba el rechazo {$code}.");
    }

    /** @param  list<array<string, mixed>>  $stages */
    private function plan(array $stages): array
    {
        return ['pipelineId' => 'plan-1', 'stages' => $stages];
    }

    /** @param  list<string>  $dependsOn  @param  list<string>  $paths */
    private function stage(string $id, string $agent = 'coder', string $repository = 'api', array $dependsOn = [], array $paths = ['src/']): array
    {
        return ['id' => $id, 'prompt' => "Trabajo de {$id}", 'agent' => $agent, 'repository' => $repository, 'dependsOn' => $dependsOn, 'paths' => $paths];
    }
}
