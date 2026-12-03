<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La lista de conversaciones filtra por usuario y ordena por la última actividad. PostgreSQL no crea
 * índice para una clave foránea, así que sin este recorría la tabla entera.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversaciones', function (Blueprint $table) {
            $table->index(['user_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::table('conversaciones', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'updated_at']);
        });
    }
};
