<?php

namespace App\Services\Agent\Tools;

use App\Services\Plans\PlanCatalog;
use App\Services\Plans\ProtectedFiles;
use App\Services\Plans\RepositoryPaths;
use FilesystemIterator;
use Generator;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Tools\ToolProperty;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * `buscar_texto`: las líneas que contienen un texto literal, en las rutas de la etapa. No entra en
 * enlaces (tampoco duros), en lo protegido ni en las dependencias instaladas.
 */
final class SearchFilesTool extends StageTool
{
    public function __construct(PlanCatalog $catalog, private readonly int $fileBytes, private readonly int $matches, private readonly int $files, private readonly int $seconds)
    {
        parent::__construct($catalog);
        $this->name = 'buscar_texto';
        $this->description = 'Busca un texto literal, sin distinguir mayúsculas, en los archivos de la etapa.';
    }

    protected function properties(): array
    {
        return [
            ToolProperty::make(name: 'texto', type: PropertyType::STRING, description: 'El texto, de 2 a 200 caracteres.', required: true),
            ToolProperty::make(name: 'ruta', type: PropertyType::STRING, description: 'Opcional. Una carpeta o un archivo; sin ella, todas las rutas de la etapa.'),
        ];
    }

    public function __invoke(string $texto, ?string $ruta = null): ToolOutput|string
    {
        $this->authorize($this->name);
        if (mb_strlen($texto) < 2 || mb_strlen($texto) > 200) {
            return $this->refuse($this->name, 'TEXTO_INVALIDO', 'El texto debe tener de 2 a 200 caracteres.');
        }
        $root = $this->root();
        if ($root === null) {
            return $this->refuse($this->name, 'REPOSITORIO_NO_DISPONIBLE', 'La carpeta del repositorio no está en este servidor.');
        }
        $paths = [];
        if ($ruta !== null && $ruta !== '') {
            $path = $this->readable($root, $ruta);
            if ($path instanceof ToolOutput) {
                return $path;
            }
            $paths = [$path];
        } else {
            foreach ($this->stage->rutas as $allowed) {
                $path = RepositoryPaths::inside($root, $allowed, $this->stage->rutas);
                if ($path !== null && ! ProtectedFiles::hides($root, $path)) {
                    $paths[] = $path;
                }
            }
        }

        [$found, $cut] = $this->search($root, $paths, $texto);
        $this->log($this->name, 'LEIDO');

        return json_encode(['resultados' => $found, 'recortado' => $cut], self::JSON_FLAGS);
    }

    /**
     * @param  list<string>  $paths
     * @return array{list<array{ruta: string, linea: int, texto: string}>, bool}
     */
    private function search(string $root, array $paths, string $text): array
    {
        $found = [];
        $seen = 0;
        $deadline = microtime(true) + $this->seconds;
        foreach ($this->filesIn($root, $paths) as $path) {
            if (++$seen > $this->files || microtime(true) > $deadline) {
                return [$found, true];
            }
            $content = filesize("{$root}/{$path}") > $this->fileBytes ? '' : (string) @file_get_contents("{$root}/{$path}", length: $this->fileBytes);
            if (str_contains($content, "\0") || mb_stripos($content, $text) === false) {
                continue;
            }
            foreach (explode("\n", $content) as $index => $line) {
                if (mb_stripos($line, $text) === false) {
                    continue;
                }
                if (count($found) >= $this->matches) {
                    return [$found, true];
                }
                $found[] = ['ruta' => mb_scrub($path, 'UTF-8'), 'linea' => $index + 1, 'texto' => mb_substr(trim(mb_scrub($line, 'UTF-8')), 0, 200)];
            }
        }

        return [$found, false];
    }

    /**
     * @param  list<string>  $paths
     * @return Generator<int, string>
     */
    private function filesIn(string $root, array $paths): Generator
    {
        $wanted = fn (SplFileInfo $file) => ! $file->isLink()
            && ! ProtectedFiles::covers($file->getFilename())
            && ! ProtectedFiles::hasOtherName($file->getPathname())
            && ! ($file->isDir() && in_array($file->getFilename(), ['vendor', 'node_modules'], true));
        foreach ($paths as $path) {
            if (is_file("{$root}/{$path}")) {
                yield $path;

                continue;
            }
            if (! is_dir("{$root}/{$path}")) {
                continue;
            }
            $files = new RecursiveIteratorIterator(
                new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator("{$root}/{$path}", FilesystemIterator::SKIP_DOTS), $wanted),
                RecursiveIteratorIterator::LEAVES_ONLY,
                RecursiveIteratorIterator::CATCH_GET_CHILD,
            );
            foreach ($files as $file) {
                if ($file->isFile()) {
                    yield substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }
    }
}
