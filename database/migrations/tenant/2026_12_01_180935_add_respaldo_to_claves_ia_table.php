<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T03: cada usuario guarda varias claves de IA, de cualquier proveedor, y el agente las prueba en orden
 * de creación hasta que una responde. Las claves existentes quedan como su clave 'Personal'.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('claves_ia', function (Blueprint $table) {
            // Distingue dos claves del mismo proveedor ("Personal", "Trabajo").
            $table->string('etiqueta', 100)->default('Personal')->after('proveedor');
            // Solo Ollama y las APIs compatibles con OpenAI: dónde está el servidor.
            $table->string('url', 500)->nullable()->after('clave');
            // El usuario la apaga sin borrarla.
            $table->boolean('habilitada')->default(true)->after('url');
            // El proveedor la rechazó (401/403): no se usa hasta que el usuario la reemplace.
            $table->boolean('invalida')->default(false)->after('habilitada');

            $table->dropUnique(['user_id', 'proveedor']);
            $table->unique(['user_id', 'proveedor', 'etiqueta']);
        });
    }

    public function down(): void
    {
        Schema::table('claves_ia', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'proveedor', 'etiqueta']);
            $table->unique(['user_id', 'proveedor']);
            $table->dropColumn(['etiqueta', 'url', 'habilitada', 'invalida']);
        });
    }
};
