<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Si la etapa solo lee o también escribe. Sin decirlo, se exige el permiso mayor. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('etapas_ejecucion', fn (Blueprint $table) => $table->string('acceso', 10)->default('escribir'));
    }

    public function down(): void
    {
        Schema::table('etapas_ejecucion', fn (Blueprint $table) => $table->dropColumn('acceso'));
    }
};
