<?php

namespace App\Plans;

use App\Permissions\Catalog;
use App\Permissions\PermissionCatalog;
use App\Plans\Exceptions\PlanRejected;
use App\Plans\Paths\PathRules;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

/**
 * Comprueba un plan propuesto por el agente, en este orden: formato (esquema de la herramienta),
 * estructura (etapas y dependencias) y permisos de cada etapa contra el catálogo vigente.
 *
 * Los permisos no se comprueban con el esquema, sino aquí: así el modelo recibe un motivo concreto
 * por etapa (agente o repositorio no autorizado) en lugar de un error de formato.
 */
final class PlanValidator
{
    /** El motivo que recibe el modelo por cada regla de permisos que la etapa no cumple. */
    private const MESSAGES = [
        'AGENTE_NO_AUTORIZADO' => 'El usuario no tiene ese agente en ese repositorio.',
        'DESTINO_NO_AUTORIZADO' => 'El usuario no tiene ese repositorio.',
        'PLAN_NO_AUTORIZADO' => 'El usuario no puede proponer planes en ese repositorio.',
        'APROBACION_NO_AUTORIZADA' => 'El usuario no puede aprobar planes en ese repositorio.',
        'SOLO_LECTURA' => 'El usuario puede leer ese repositorio, pero no escribir en él.',
    ];

    private readonly object $schema;

    public function __construct(string $definitionPath)
    {
        $this->schema = json_decode((string) file_get_contents($definitionPath), false, 512, JSON_THROW_ON_ERROR)->parameters;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  bool  $approving  si el usuario lo aprueba: exige también `plan.approve`
     * @return array{aprobado: true, etapas: list<array{etapaId: string, aprobado: bool, motivos: list<array<string, mixed>>}>}
     *
     * @throws PlanRejected
     */
    public function validate(array $plan, Catalog $catalog, bool $approving = false): array
    {
        $this->checkFormat($plan);
        $this->checkDependencies($plan['stages']);

        $stages = array_map(fn (array $stage) => $this->checkStage($stage, $catalog, $approving), $plan['stages']);
        $validation = ['aprobado' => array_all($stages, fn (array $stage) => $stage['aprobado']), 'etapas' => $stages];

        if (! $validation['aprobado']) {
            throw new PlanRejected('PERMISOS_PLAN_RECHAZADOS', 'El plan pide agentes, repositorios o rutas no autorizados.', $validation);
        }

        return $validation;
    }

    /** @param  array<string, mixed>  $plan */
    private function checkFormat(array $plan): void
    {
        $validator = new Validator;
        $validator->setMaxErrors(10);
        // Opis valida objetos JSON: se convierte el array asociativo de vuelta a su forma JSON.
        $result = $validator->validate(json_decode(json_encode($plan, JSON_THROW_ON_ERROR)), $this->schema);

        if (! $result->isValid()) {
            throw new PlanRejected('FORMATO_INVALIDO', 'El plan no cumple el esquema de la herramienta.', (new ErrorFormatter)->format($result->error()));
        }
    }

    /**
     * Orden topológico (Kahn): O(etapas + dependencias), sin recursión.
     *
     * @param  list<array{id: string, dependsOn: list<string>}>  $stages
     */
    private function checkDependencies(array $stages): void
    {
        $pending = [];
        $dependents = [];
        foreach ($stages as ['id' => $id, 'dependsOn' => $dependsOn]) {
            if (isset($pending[$id])) {
                throw new PlanRejected('ETAPA_DUPLICADA', 'El plan repite identificadores de etapa.', ['id' => $id]);
            }
            $pending[$id] = count($dependsOn);
            $dependents[$id] = [];
        }

        foreach ($stages as ['id' => $id, 'dependsOn' => $dependsOn]) {
            foreach ($dependsOn as $dependency) {
                if ($dependency === $id) {
                    throw new PlanRejected('DEPENDENCIA_PROPIA', 'Una etapa no puede depender de sí misma.', ['id' => $id]);
                }
                if (! isset($pending[$dependency])) {
                    throw new PlanRejected('DEPENDENCIA_INEXISTENTE', 'La etapa depende de una etapa que no existe.', ['id' => $id, 'dependencia' => $dependency]);
                }
                $dependents[$dependency][] = $id;
            }
        }

        $ready = array_keys(array_filter($pending, fn (int $count) => $count === 0));
        for ($i = 0; $i < count($ready); $i++) {
            foreach ($dependents[$ready[$i]] as $id) {
                if (--$pending[$id] === 0) {
                    $ready[] = $id;
                }
            }
        }

        if (count($ready) !== count($stages)) {
            throw new PlanRejected('DEPENDENCIAS_CICLICAS', 'El plan tiene dependencias cíclicas.');
        }
    }

    /**
     * @param  array{id: string, agent: string, repository: string, prompt: string, access?: string, paths: list<string>}  $stage
     * @return array{etapaId: string, aprobado: bool, motivos: list<array<string, mixed>>}
     */
    private function checkStage(array $stage, Catalog $catalog, bool $approving): array
    {
        $reasons = [...$this->permissionReasons($stage, $catalog, $approving), ...$this->pathReasons($stage)];

        return ['etapaId' => $stage['id'], 'aprobado' => $reasons === [], 'motivos' => $reasons];
    }

    /**
     * Lo que el usuario no puede de lo que pide la etapa. Los agentes, los repositorios y los permisos salen
     * del catálogo del usuario en su empresa: aquí no se nombra ninguno.
     *
     * @param  array{agent: string, repository: string, access?: string}  $stage
     * @return list<array<string, mixed>>
     */
    private function permissionReasons(array $stage, Catalog $catalog, bool $approving): array
    {
        ['agent' => $agent, 'repository' => $repository] = $stage;

        // Cada fila es una regla y dice si falla. Sin el repositorio, el motivo es ese; el agente solo se
        // señala si no lo tiene en ninguno.
        $failed = array_filter($catalog->hasRepository($repository) ? [
            'AGENTE_NO_AUTORIZADO' => ! $catalog->hasAgentIn($repository, $agent),
            'PLAN_NO_AUTORIZADO' => ! $catalog->can($repository, PermissionCatalog::CREATE_PLAN),
            'APROBACION_NO_AUTORIZADA' => $approving && ! $catalog->can($repository, PermissionCatalog::APPROVE_PLAN),
            'SOLO_LECTURA' => ! $catalog->allows($repository, $stage['access'] ?? 'escribir'),
        ] : [
            'AGENTE_NO_AUTORIZADO' => ! array_key_exists($agent, $catalog->agents),
            'DESTINO_NO_AUTORIZADO' => true,
        ]);

        return array_map(fn (string $code) => [
            'codigo' => $code,
            'mensaje' => self::MESSAGES[$code],
            ...($code === 'AGENTE_NO_AUTORIZADO' ? ['agente' => $agent] : ['repositorio' => $repository]),
        ], array_keys($failed));
    }

    /**
     * Las rutas que la etapa no puede declarar y las prohibidas que nombran sus instrucciones. Qué ruta sirve
     * lo decide PathRules.
     *
     * @param  array{prompt: string, paths: list<string>}  $stage
     * @return list<array<string, mixed>>
     */
    private function pathReasons(array $stage): array
    {
        $reasons = [];
        foreach ($stage['paths'] as $path) {
            if (($problem = PathRules::problemWith($path)) !== null) {
                $reasons[] = ['codigo' => 'RUTA_NO_AUTORIZADA', 'mensaje' => $problem, 'ruta' => $path];
            }
        }
        foreach (PathRules::forbiddenIn($stage['prompt']) as $path) {
            $reasons[] = ['codigo' => 'INSTRUCCION_NO_AUTORIZADA', 'mensaje' => 'Las instrucciones de la etapa piden una ruta fuera del repositorio.', 'ruta' => $path];
        }

        return $reasons;
    }
}
