<?php

namespace App\Services\Plans;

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
    private readonly object $schema;

    public function __construct(string $definitionPath)
    {
        $this->schema = json_decode((string) file_get_contents($definitionPath), false, 512, JSON_THROW_ON_ERROR)->parameters;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array{aprobado: true, etapas: list<array{etapaId: string, aprobado: bool, motivos: list<array<string, mixed>>}>}
     *
     * @throws PlanRejected
     */
    public function validate(array $plan, Catalog $catalog): array
    {
        $this->checkFormat($plan);
        $this->checkDependencies($plan['stages']);

        $stages = array_map(fn (array $stage) => $this->checkStage($stage, $catalog), $plan['stages']);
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
    private function checkStage(array $stage, Catalog $catalog): array
    {
        $reasons = [];
        if (! $catalog->hasAgent($stage['agent'])) {
            $reasons[] = ['codigo' => 'AGENTE_NO_AUTORIZADO', 'mensaje' => 'El usuario no tiene ese agente.', 'agente' => $stage['agent']];
        }
        if (! $catalog->hasRepository($stage['repository'])) {
            $reasons[] = ['codigo' => 'DESTINO_NO_AUTORIZADO', 'mensaje' => 'El usuario no tiene ese repositorio.', 'repositorio' => $stage['repository']];
        }
        $access = $stage['access'] ?? 'escribir';
        foreach ($stage['paths'] as $path) {
            if ($catalog->hasRepository($stage['repository']) && PathRules::relative($path) !== null && ! $catalog->allows($stage['repository'], $path, $access)) {
                $reasons[] = $catalog->allows($stage['repository'], $path, 'leer')
                    ? ['codigo' => 'SOLO_LECTURA', 'mensaje' => 'El usuario puede leer esa ruta, pero no escribir en ella.', 'ruta' => $path]
                    : ['codigo' => 'CARPETA_NO_AUTORIZADA', 'mensaje' => 'El usuario no tiene permiso en esa ruta.', 'ruta' => $path];
            }
            if (PathRules::relative($path) === null) {
                $reasons[] = ['codigo' => 'RUTA_NO_AUTORIZADA', 'mensaje' => 'La ruta debe ser relativa al repositorio y concreta.', 'ruta' => $path];
            }
        }

        foreach (PromptPaths::forbidden($stage['prompt']) as $path) {
            $reasons[] = ['codigo' => 'INSTRUCCION_NO_AUTORIZADA', 'mensaje' => 'Las instrucciones de la etapa piden una ruta fuera del repositorio.', 'ruta' => $path];
        }

        return ['etapaId' => $stage['id'], 'aprobado' => $reasons === [], 'motivos' => $reasons];
    }
}
