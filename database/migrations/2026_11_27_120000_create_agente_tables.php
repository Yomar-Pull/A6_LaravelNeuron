<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que NeuronAI guarda del agente, dentro del tenant. Las columnas en inglés son las que exigen
 * EloquentMessageStore y EloquentPersistence de NeuronAI; las tablas y tenant_id son nuestras.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Historial de cada hilo, un mensaje por fila. El id autoincremental fija el orden del hilo.
        Schema::create('mensajes_agente', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->string('thread_id');
            $table->string('message_id');
            $table->string('role', 32);
            $table->json('content');
            $table->json('meta')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->unique(['thread_id', 'message_id']);
            $table->index(['tenant_id', 'thread_id']);
        });

        // Estado de cada ejecución (pasos, pausas, aprobaciones), para retomarla en otro proceso.
        Schema::create('ejecuciones_agente', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->string('partition', 510);
            $table->string('key', 510);
            $table->longText('value');
            $table->timestamps();

            $table->unique(['partition', 'key']);
            $table->index(['tenant_id', 'partition']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ejecuciones_agente');
        Schema::dropIfExists('mensajes_agente');
    }
};
