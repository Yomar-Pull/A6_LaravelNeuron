<?php

namespace App\Neuron\Tools;

use App\Models\ExecutionStage;
use App\Permissions\UserCatalog;
use App\Plans\Paths\ProtectedFiles;
use App\Plans\Paths\RepositoryPaths;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Tools\ToolProperty;

/**
 * `listar_archivos`: lo que hay en una carpeta de la etapa. No muestra lo protegido, los enlaces que
 * llevan fuera de las rutas de la etapa ni los enlaces duros.
 */
final class ListFilesTool extends StageTool
{
    protected string $name = 'listar_archivos';

    protected ?string $description = 'Lista los archivos y carpetas de una carpeta del repositorio de la etapa. Las carpetas terminan en /.';

    public function __construct(
        ExecutionStage $stage,
        int $userId,
        UserCatalog $catalog,
        private readonly int $limit,
    ) {
        parent::__construct($stage, $userId, $catalog);
    }

    protected function properties(): array
    {
        return [ToolProperty::make(name: 'ruta', type: PropertyType::STRING, description: 'Opcional. La carpeta, relativa a la raíz del repositorio; sin ella, las rutas de la etapa.')];
    }

    public function __invoke(?string $ruta = null): ToolOutput|string
    {
        $this->authorize($this->name);
        $root = $this->root();
        if ($ruta === null || $ruta === '') {
            $this->log($this->name, 'LEIDO');

            return json_encode(['entradas' => array_values(array_filter($this->stage->rutas, fn (string $path) => RepositoryPaths::inside($root, $path, $this->stage->rutas) !== null && ! ProtectedFiles::hides($root, $path))), 'recortado' => false], self::JSON_FLAGS);
        }
        $path = $this->readable($root, $ruta);
        if ($path instanceof ToolOutput) {
            return $path;
        }
        $names = is_dir("{$root}/{$path}") ? @scandir("{$root}/{$path}") : false;
        if ($names === false) {
            return $this->refuse($this->name, 'NO_ES_CARPETA', 'Esa ruta no es una carpeta que se pueda leer.', ['ruta' => $ruta]);
        }
        $entries = [];
        foreach (array_diff($names, ['.', '..']) as $name) {
            $real = RepositoryPaths::inside($root, "{$path}/{$name}", $this->stage->rutas);
            if ($real !== null && ! ProtectedFiles::covers($name) && ! ProtectedFiles::hides($root, $real)) {
                $entries[] = mb_scrub("{$path}/{$name}", 'UTF-8').(is_dir("{$root}/{$real}") ? '/' : '');
            }
        }
        $this->log($this->name, 'LEIDO');

        return json_encode(['entradas' => array_slice($entries, 0, $this->limit), 'recortado' => count($entries) > $this->limit], self::JSON_FLAGS);
    }
}
