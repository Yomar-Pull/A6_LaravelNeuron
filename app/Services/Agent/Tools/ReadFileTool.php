<?php

namespace App\Services\Agent\Tools;

use App\Services\Plans\PlanCatalog;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Tools\ToolProperty;

/**
 * `leer_archivo`: las líneas de un archivo de texto dentro de las rutas de la etapa.
 */
final class ReadFileTool extends StageTool
{
    public function __construct(PlanCatalog $catalog, private readonly int $fileBytes, private readonly int $outputBytes, private readonly int $lines)
    {
        parent::__construct($catalog);
        $this->name = 'leer_archivo';
        $this->description = 'Lee un archivo de texto del repositorio de la etapa. Si es largo, pide el resto con `desde`.';
    }

    protected function properties(): array
    {
        return [
            ToolProperty::make(name: 'ruta', type: PropertyType::STRING, description: 'El archivo, relativo a la raíz del repositorio y dentro de las rutas de la etapa.', required: true),
            ToolProperty::make(name: 'desde', type: PropertyType::INTEGER, description: 'Opcional. La primera línea; sin ella, la 1.'),
        ];
    }

    public function __invoke(string $ruta, int $desde = 1): ToolOutput|string
    {
        $this->authorize($this->name);
        $root = $this->root();
        if ($root === null) {
            return $this->refuse($this->name, 'REPOSITORIO_NO_DISPONIBLE', 'La carpeta del repositorio no está en este servidor.');
        }
        $path = $this->readable($root, $ruta);
        if ($path instanceof ToolOutput) {
            return $path;
        }
        // Solo archivos comunes: abrir una tubería o un dispositivo podría no terminar nunca.
        if (! is_file("{$root}/{$path}")) {
            return $this->refuse($this->name, 'NO_ES_ARCHIVO', 'Esa ruta no es un archivo; usa listar_archivos.', ['ruta' => $ruta]);
        }
        $content = @file_get_contents("{$root}/{$path}", length: $this->fileBytes + 1);
        if ($content === false) {
            return $this->refuse($this->name, 'NO_SE_PUDO_LEER', 'El archivo no se pudo leer.', ['ruta' => $ruta]);
        }
        if (strlen($content) > $this->fileBytes) {
            return $this->refuse($this->name, 'ARCHIVO_MUY_GRANDE', "El archivo pasa de {$this->fileBytes} bytes; usa buscar_texto.", ['ruta' => $ruta]);
        }
        if (str_contains($content, "\0")) {
            return $this->refuse($this->name, 'ARCHIVO_BINARIO', 'El archivo no es de texto.', ['ruta' => $ruta]);
        }
        $all = explode("\n", rtrim($content, "\n"));
        $first = max(1, $desde);
        $shown = [];
        $bytes = 0;
        foreach (array_slice($all, $first - 1, $this->lines) as $line) {
            $bytes += strlen($line) + 1;
            if ($bytes > $this->outputBytes && $shown !== []) {
                break;
            }
            $shown[] = mb_scrub(substr($line, 0, $this->outputBytes), 'UTF-8');
        }
        $last = $first - 1 + count($shown);
        $this->log($this->name, 'LEIDO');

        return json_encode([
            'ruta' => $path,
            'desde' => $first,
            'lineas' => count($shown),
            'total' => count($all),
            'siguiente' => $last < count($all) && $shown !== [] ? $last + 1 : null,
            'contenido' => implode("\n", $shown),
        ], self::JSON_FLAGS);
    }
}
