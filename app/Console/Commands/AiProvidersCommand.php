<?php

namespace App\Console\Commands;

use App\Models\AiProvider;
use App\Neuron\Providers\ProviderFactory;
use Illuminate\Console\Command;

/**
 * El catálogo de proveedores de IA (global). Sin nombre, lo lista; con nombre, crea o cambia ese
 * proveedor. Lo que se habilita aparece al instante en GET /api/providers y en el frontend.
 *
 *   php artisan ia:proveedores
 *   php artisan ia:proveedores openrouter --modelo=<slug del modelo> --habilitar
 *   php artisan ia:proveedores mi-gateway --conector=openai_compatible --url=https://llm.interno/v1 --modelo=… --habilitar
 *   php artisan ia:proveedores anthropic --url=http://127.0.0.1:8090/v1     (un servidor falso para pruebas)
 */
class AiProvidersCommand extends Command
{
    protected $signature = 'ia:proveedores
        {nombre? : El proveedor a crear o cambiar; sin él, lista el catálogo}
        {--conector= : La clase de NeuronAI que lo llama (obligatorio al crear)}
        {--modelo= : El modelo por defecto}
        {--url= : La URL del proveedor}
        {--sin-url : Quita la URL (vuelve a la de NeuronAI)}
        {--requiere-url : Cada clave debe traer la URL de su servidor si el proveedor no tiene una}
        {--no-requiere-url : Deja de pedirla}
        {--habilitar : Los usuarios pueden guardar claves de este proveedor}
        {--deshabilitar : Deja de ofrecerse; las claves que ya existen no se usan}';

    protected $description = 'Lista o configura el catálogo de proveedores de IA';

    public function handle(): int
    {
        $name = $this->argument('nombre');
        if ($name === null) {
            $this->list();

            return self::SUCCESS;
        }

        $provider = AiProvider::query()->firstOrNew(['nombre' => $name]);
        $connector = $this->option('conector') ?? $provider->conector;
        if (! in_array($connector, ProviderFactory::CONNECTORS, true)) {
            $this->error('Conector inválido o faltante. Opciones: '.implode(', ', ProviderFactory::CONNECTORS).'.');

            return self::FAILURE;
        }
        $provider->conector = $connector;
        if ($this->option('modelo') !== null) {
            $provider->modelo = $this->option('modelo');
        }
        if ($this->option('url') !== null) {
            $provider->url = $this->option('url');
        }
        if ($this->option('sin-url')) {
            $provider->url = null;
        }
        if ($this->option('requiere-url') || $this->option('no-requiere-url')) {
            $provider->requiere_url = (bool) $this->option('requiere-url');
        }
        if ($this->option('deshabilitar')) {
            $provider->habilitado = false;
        }
        if ($this->option('habilitar')) {
            if (($provider->modelo ?? '') === '') {
                $this->error("Para habilitar {$name} falta su modelo: --modelo=…");

                return self::FAILURE;
            }
            $provider->habilitado = true;
        }

        $created = ! $provider->exists;
        $provider->save();
        $this->info(($created ? 'Creado' : 'Actualizado').": {$name}");
        $this->list();

        return self::SUCCESS;
    }

    private function list(): void
    {
        $this->table(
            ['Proveedor', 'Conector', 'Modelo', 'URL', 'Clave trae URL', 'Habilitado'],
            AiProvider::query()->orderBy('id')->get()->map(fn (AiProvider $provider) => [
                $provider->nombre,
                $provider->conector,
                $provider->modelo ?? '—',
                $provider->url ?? '(la de NeuronAI)',
                $provider->needsKeyUrl() ? 'sí' : 'no',
                $provider->habilitado ? 'sí' : 'no',
            ])->all(),
        );
    }
}
