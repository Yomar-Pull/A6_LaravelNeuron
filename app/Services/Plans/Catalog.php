<?php

namespace App\Services\Plans;

/**
 * Lo que un usuario puede delegar en este momento: sus agentes y sus repositorios, indexados por slug.
 * Puede mandar cualquiera de sus agentes a cualquiera de sus repositorios.
 */
final readonly class Catalog
{
    /**
     * @param  array<string, ?string>  $agents  slug => descripción
     * @param  list<string>  $repositories  slugs
     */
    public function __construct(
        public array $agents,
        private array $repositories,
    ) {}

    public function hasAgent(string $slug): bool
    {
        return array_key_exists($slug, $this->agents);
    }

    public function hasRepository(string $slug): bool
    {
        return in_array($slug, $this->repositories, true);
    }

    /** @return list<string> */
    public function agentSlugs(): array
    {
        return array_keys($this->agents);
    }

    /** @return list<string> */
    public function repositorySlugs(): array
    {
        return $this->repositories;
    }

    /**
     * Lo que ve el modelo y el frontend: sin `ruta_raiz` ni `github`.
     *
     * @return array{agentes: list<array{id: string, descripcion: ?string}>, repositorios: list<array{id: string}>}
     */
    public function toArray(): array
    {
        return [
            'agentes' => array_map(fn (string $slug) => ['id' => $slug, 'descripcion' => $this->agents[$slug]], $this->agentSlugs()),
            'repositorios' => array_map(fn (string $slug) => ['id' => $slug], $this->repositories),
        ];
    }
}
