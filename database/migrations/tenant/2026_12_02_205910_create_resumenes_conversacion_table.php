<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El resumen de lo que el modelo ya no recibe de una conversación larga: los mensajes archivados hasta
 * `ultimo_mensaje_id` (mensajes_agente). Los mensajes no se borran.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('resumenes_conversacion', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('conversacion_id')->unique()->constrained('conversaciones')->cascadeOnDelete();
            $table->text('contenido');
            // Sin clave foránea: al borrar la conversación, sus mensajes se borran antes que ella.
            $table->unsignedBigInteger('ultimo_mensaje_id');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resumenes_conversacion');
    }
};
