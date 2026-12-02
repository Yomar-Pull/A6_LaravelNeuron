<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** T11: lo que pasa en cada etapa, en orden. El id es el cursor con el que el frontend pide lo nuevo. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('eventos_etapa', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('plan_id')->constrained('planes_ejecucion')->cascadeOnDelete();
            $table->foreignUlid('etapa_ejecucion_id')->constrained('etapas_ejecucion')->cascadeOnDelete();
            $table->unsignedSmallInteger('intento');
            $table->string('tipo', 20);
            $table->string('herramienta', 120)->nullable();
            $table->json('detalle')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['plan_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('eventos_etapa');
    }
};
