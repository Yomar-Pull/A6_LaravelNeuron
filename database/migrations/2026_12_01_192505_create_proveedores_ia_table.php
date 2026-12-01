<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El catálogo de proveedores de IA, el mismo para todos los tenants: para cuáles se pueden guardar
 * claves (GET /api/providers), con qué conector de NeuronAI se llaman y con qué modelo. Se gestiona
 * con `php artisan ia:proveedores`, sin tocar código, configuración ni el frontend.
 *
 * Trae los proveedores comunes. Solo Anthropic queda habilitado: los demás se habilitan cuando se les
 * pone un modelo, después de probar que llaman bien a las herramientas del agente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proveedores_ia', function (Blueprint $table) {
            $table->id();
            // Lo que ve el usuario y lo que guarda cada clave (claves_ia.proveedor).
            $table->string('nombre', 60)->unique();
            // La clase de NeuronAI que lo llama (ver ProviderFactory::CONNECTORS).
            $table->string('conector', 40);
            // El modelo por defecto; una clave puede usar otro.
            $table->string('modelo', 200)->nullable();
            // La URL del proveedor. Vacía: la de NeuronAI para ese conector.
            $table->string('url', 500)->nullable();
            // Sin URL aquí, cada clave trae la suya (Ollama, una API compatible con OpenAI propia, Azure).
            $table->boolean('requiere_url')->default(false);
            $table->boolean('habilitado')->default(false);
            $table->timestamps();
        });

        $now = now();
        DB::table('proveedores_ia')->insert(array_map(fn (array $row) => $row + [
            'modelo' => null, 'url' => null, 'requiere_url' => false, 'habilitado' => false, 'created_at' => $now, 'updated_at' => $now,
        ], [
            ['nombre' => 'anthropic', 'conector' => 'anthropic', 'modelo' => config('agent.model.name'), 'habilitado' => true],
            ['nombre' => 'openai', 'conector' => 'openai'],
            ['nombre' => 'gemini', 'conector' => 'gemini'],
            ['nombre' => 'mistral', 'conector' => 'mistral'],
            ['nombre' => 'deepseek', 'conector' => 'deepseek'],
            ['nombre' => 'grok', 'conector' => 'grok'],
            ['nombre' => 'cohere', 'conector' => 'cohere'],
            ['nombre' => 'huggingface', 'conector' => 'huggingface'],
            ['nombre' => 'zai', 'conector' => 'zai'],
            ['nombre' => 'alibaba', 'conector' => 'alibaba'],
            ['nombre' => 'openrouter', 'conector' => 'openai_compatible', 'url' => 'https://openrouter.ai/api/v1'],
            ['nombre' => 'groq', 'conector' => 'openai_compatible', 'url' => 'https://api.groq.com/openai/v1'],
            ['nombre' => 'together', 'conector' => 'openai_compatible', 'url' => 'https://api.together.xyz/v1'],
            ['nombre' => 'openai_compatible', 'conector' => 'openai_compatible', 'requiere_url' => true],
            ['nombre' => 'azure_openai', 'conector' => 'azure_openai', 'requiere_url' => true],
            ['nombre' => 'ollama', 'conector' => 'ollama', 'requiere_url' => true],
        ]));
    }

    public function down(): void
    {
        Schema::dropIfExists('proveedores_ia');
    }
};
