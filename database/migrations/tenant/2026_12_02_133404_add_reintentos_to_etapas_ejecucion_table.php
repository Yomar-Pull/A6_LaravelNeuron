<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** T11: cuántas veces empezó cada etapa, cuándo se reintenta y por qué falló. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('etapas_ejecucion', function (Blueprint $table) {
            $table->unsignedSmallInteger('intentos')->default(0);
            $table->timestamp('proximo_reintento_en')->nullable();
            // Un motivo que el usuario puede leer, nunca el error interno.
            $table->string('error', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('etapas_ejecucion', function (Blueprint $table) {
            $table->dropColumn(['intentos', 'proximo_reintento_en', 'error']);
        });
    }
};
