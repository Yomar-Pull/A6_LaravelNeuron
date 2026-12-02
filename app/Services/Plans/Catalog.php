<?php

namespace App\Services\Plans;

/**
 * Lo que un usuario puede delegar en este momento: sus agentes y sus repositorios, indexados por slug.
 * Puede mandar cualquiera de sus agentes a cualquiera de sus repositorios, en las carpetas y con el nivel
 * (leer o escribir) que tiene en cada uno.
 */
final readonly class Catalog
{
    /**
     * @param  array<string, ?string>  $agents  slug => descripción
     * @param  array<string, list<array{ruta: string, nivel: string}>>  $repositories  slug => lo que puede en él (`ruta` vacía: todo)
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
        return array_key_exists($slug, $this->repositories);
    }

    /** Si puede leer o escribir en esa ruta: algún permiso la cubre con ese nivel. Escribir incluye leer. */
    public function allows(string $repository, string $path, string $level): bool
    {
        $path = PathRules::relative($path);

        return $path !== null && array_any(
            $this->repositories[$repository] ?? [],
            fn (array $grant) => ($grant['nivel'] === 'escribir' || $level === 'leer')
                && ($grant['ruta'] === '' || $path === $grant['ruta'] || str_starts_with($path, $grant['ruta'].'/')),
        );
    }

    /** Qué puede hacer en cada repositorio, para que el modelo proponga solo eso. */
    public function repositoryGuide(): string
    {
        return implode("\n", array_map(
            fn (string $slug) => "- {$slug}: ".implode('; ', array_map(
                fn (array $grant) => $grant['nivel'].' en '.($grant['ruta'] === '' ? 'todo' : $grant['ruta'].'/'),
                $this->repositories[$slug],
            )),
            $this->repositorySlugs(),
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

    /**
     * Lo que ve el modelo y el frontend: sin `ruta_raiz` ni `github`.
     *
     * @return array{agentes: list<array{id: string, descripcion: ?string}>, repositorios: list<array{id: string}>}
     */
    public function toArray(): array
    {
        return [
            'agentes' => array_map(fn (string $slug) => ['id' => $slug, 'descripcion' => $this->agents[$slug]], $this->agentSlugs()),
            'repositorios' => array_map(fn (string $slug) => ['id' => $slug], $this->repositorySlugs()),
        ];
    }
}
