<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T04: los planes de ejecución que el agente propuso y Laravel aprobó. Solo se guardan los aprobados:
 * uno rechazado vuelve al modelo con sus motivos para que lo corrija.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('planes_ejecucion', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('conversacion_id')->constrained('conversaciones')->cascadeOnDelete();
            // Nombre que el modelo le da al plan: repetirlo con el mismo plan reutiliza el registro.
            $table->string('pipeline_id', 120);
            // sha256 del plan con las claves ordenadas: distingue un reintento de un plan distinto.
            $table->char('huella', 64);
            $table->json('plan');
            $table->json('validacion');
            $table->string('estado')->default('registrado');
            $table->timestamps();

            $table->unique(['conversacion_id', 'pipeline_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('planes_ejecucion');
    }
};
