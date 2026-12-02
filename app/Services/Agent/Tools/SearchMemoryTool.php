<?php

namespace App\Services\Agent\Tools;

use App\Models\Memory;
use Illuminate\Support\Str;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolProperty;

/**
 * `buscar_memoria`: busca por palabras entre las memorias del usuario (alguna de las palabras en el
 * texto) y devuelve un extracto de cada una, las más recientes primero. Sin palabras, lista las últimas.
 * El texto completo se pide con leer_memoria.
 */
final class SearchMemoryTool extends MemoryTool
{
    public const LIMIT = 10;

    protected string $name = 'buscar_memoria';

    protected ?string $description = 'Busca entre lo que el usuario te pidió recordar en conversaciones anteriores. Úsala cuando la pregunta pueda depender de algo que el usuario ya te dijo (sus convenciones, preferencias o datos de un repositorio). Devuelve el id y un extracto de cada memoria.';

    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'consulta',
                type: PropertyType::STRING,
                description: 'Palabras a buscar. Vacío para ver las últimas memorias.',
            ),
            $this->repositoryProperty('Solo las memorias de este repositorio (y las generales).'),
        ];
    }

    /** @return array<string, mixed> */
    public function __invoke(?string $consulta = null, ?string $repositorio = null): array
    {
        $words = array_filter(explode(' ', Str::squish((string) $consulta)), fn (string $word) => mb_strlen($word) > 2);
        $query = $this->memories()
            ->when($words !== [], fn ($query) => $query->where(function ($query) use ($words) {
                foreach ($words as $word) {
                    $query->orWhereLike('contenido', '%'.addcslashes($word, '%_\\').'%');
                }
            }))
            ->when($repositorio !== null, fn ($query) => $query->where(fn ($query) => $query->where('repositorio', $repositorio)->orWhereNull('repositorio')))
            ->latest('updated_at')
            ->latest('id');

        return [
            'total' => (clone $query)->count(),
            'memorias' => $query->limit(self::LIMIT)->get()->map(fn (Memory $memory) => [
                'id' => $memory->id,
                'repositorio' => $memory->repositorio,
                'extracto' => Str::limit($memory->contenido, 120),
            ])->all(),
        ];
    }
}
