<?php

namespace App\Services\Plans;

/**
 * Lo que un usuario puede en este momento: sus repositorios, y en cada uno sus permisos y los agentes que
 * puede mandar allí, indexados por slug.
 */
final readonly class Catalog
{
    /**
     * @param  array<string, ?string>  $agents  slug => descripción, los de todos sus repositorios
     * @param  array<string, array{permissions: list<string>, agents: list<string>}>  $repositories  por slug
     */
    public function __construct(
        public array $agents,
        private array $repositories,
    ) {}

    public function hasRepository(string $slug): bool
    {
        return array_key_exists($slug, $this->repositories);
    }

    /** Si puede mandar ese agente a ese repositorio. */
    public function hasAgentIn(string $repository, string $agent): bool
    {
        return in_array($agent, $this->repositories[$repository]['agents'] ?? [], true);
    }

    public function can(string $repository, string $permission): bool
    {
        return in_array($permission, $this->repositories[$repository]['permissions'] ?? [], true);
    }

    /** Si tiene el permiso del acceso que declara una etapa (`leer` o `escribir`). Escribir exige también leer. */
    public function allows(string $repository, string $access): bool
    {
        return $this->can($repository, PermissionCatalog::READ)
            && ($access === 'leer' || $this->can($repository, PermissionCatalog::WRITE));
    }

    /** Qué puede hacer en cada repositorio donde puede proponer planes, para que el modelo proponga solo eso. */
    public function repositoryGuide(): string
    {
        return implode("\n", array_map(
            fn (string $slug) => "- {$slug}: ".($this->allows($slug, 'escribir') ? 'leer y escribir' : 'solo leer')
                .'; agentes: '.(implode(', ', $this->repositories[$slug]['agents']) ?: 'ninguno'),
            $this->plannableSlugs(),
        ));
    }

    /** @return list<string> */
    public function agentSlugs(): array
    {
        return array_keys($this->agents);
    }

    /** @return list<string> */
    public function repositorySlugs(): array
    {
        return array_keys($this->repositories);
    }

    /** @return list<string> los repositorios donde puede proponer planes */
    public function plannableSlugs(): array
    {
        return array_values(array_filter($this->repositorySlugs(), fn (string $slug) => $this->can($slug, PermissionCatalog::CREATE_PLAN)));
    }

    /**
     * Lo que ve el modelo y el frontend: sin `ruta_raiz` ni `github`.
     *
     * @return array{agents: list<array{id: string, description: ?string}>, repositories: list<array{id: string}>}
     */
    public function toArray(): array
    {
        return [
            'agents' => array_map(fn (string $slug) => ['id' => $slug, 'description' => $this->agents[$slug]], $this->agentSlugs()),
            'repositories' => array_map(fn (string $slug) => ['id' => $slug], $this->repositorySlugs()),
        ];
    }
}
