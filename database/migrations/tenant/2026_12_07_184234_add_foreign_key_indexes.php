<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Las claves foráneas que no tenían índice. PostgreSQL no lo crea solo, y al borrar la fila referida
 * recorre la tabla entera para cumplir su regla:
 * - memorias.conversacion_id: borrar una conversación deja en null las memorias que salieron de ella.
 * - eventos_etapa.etapa_ejecucion_id: borrar una etapa (al borrar su conversación) borra sus eventos.
 * - repository_user.role_id: borrar un rol se rechaza si algún acceso directo a un repositorio lo usa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memorias', function (Blueprint $table) {
            $table->index('conversacion_id');
        });
        Schema::table('eventos_etapa', function (Blueprint $table) {
            $table->index('etapa_ejecucion_id');
        });
        Schema::table('repository_user', function (Blueprint $table) {
            $table->index('role_id');
        });
    }

    public function down(): void
    {
        Schema::table('memorias', function (Blueprint $table) {
            $table->dropIndex(['conversacion_id']);
        });
        Schema::table('eventos_etapa', function (Blueprint $table) {
            $table->dropIndex(['etapa_ejecucion_id']);
        });
        Schema::table('repository_user', function (Blueprint $table) {
            $table->dropIndex(['role_id']);
        });
    }
};
