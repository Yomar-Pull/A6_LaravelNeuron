<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los planes que el agente propuso, desde que esperan la decisión del usuario. Su id es el que usa el
 * frontend (GET /api/plans/{id}, approve, reject) durante toda la vida del plan. Al aprobarlo, el plan
 * se registra además en `planes_ejecucion`, que sigue guardando solo los aprobados.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('planes_propuestos', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->ulid('conversacion_id');
            // El id de la llamada a `registrar_plan` que NeuronAI dejó esperando la aprobación.
            $table->string('accion_id');
            $table->string('pipeline_id', 120);
            $table->json('plan');
            $table->string('estado', 20)->default('pendiente');
            $table->string('motivo', 1000)->nullable();
            $table->timestamp('decidido_en')->nullable();
            $table->timestamps();

            $table->unique(['conversacion_id', 'accion_id']);
            $table->foreign(['tenant_id', 'conversacion_id'])->references(['tenant_id', 'id'])->on('conversaciones')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('planes_propuestos');
    }
};
