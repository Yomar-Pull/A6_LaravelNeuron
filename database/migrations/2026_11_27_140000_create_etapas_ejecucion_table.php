<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Las etapas de un plan aprobado, cada una con su estado. Una etapa se encola cuando todas sus
 * dependencias terminaron; las que no dependen entre sí corren a la vez en workers distintos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('etapas_ejecucion', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('plan_id')->constrained('planes_ejecucion')->cascadeOnDelete();
            // El `id` de la etapa dentro del plan, el que usa `dependsOn`.
            $table->string('etapa_id', 120);
            $table->string('agente', 120);
            $table->string('repositorio', 120);
            $table->text('prompt');
            $table->json('rutas');
            $table->json('depende_de');
            $table->string('estado', 20)->default('pendiente');
            $table->longText('respuesta')->nullable();
            $table->timestamp('iniciada_en')->nullable();
            $table->timestamp('terminada_en')->nullable();
            $table->timestamps();

            $table->unique(['plan_id', 'etapa_id']);
            $table->index(['plan_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('etapas_ejecucion');
    }
};
