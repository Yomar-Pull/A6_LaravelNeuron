<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que el agente recuerda de un usuario entre conversaciones, cuando el usuario se lo pide
 * (herramientas guardar_memoria, buscar_memoria y leer_memoria). Cada memoria es de un usuario de su
 * tenant; `repositorio` (slug de su catálogo) la ata a un repositorio, o es general si es null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('memorias', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('repositorio', 120)->nullable();
            $table->text('contenido');
            // De qué conversación salió; la memoria sigue aunque la conversación se borre.
            $table->foreignUlid('conversacion_id')->nullable()->constrained('conversaciones')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'repositorio']);
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('memorias');
    }
};
