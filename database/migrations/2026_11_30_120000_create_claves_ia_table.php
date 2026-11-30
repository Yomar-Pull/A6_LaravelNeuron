<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La clave de IA de cada usuario: sus conversaciones y las etapas de sus planes llaman al modelo con
 * ella, nunca con la de otro. Se guarda cifrada con la APP_KEY.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('claves_ia', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('proveedor', 40);
            $table->text('clave');
            $table->timestamps();

            $table->unique(['user_id', 'proveedor']);
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('claves_ia');
    }
};
