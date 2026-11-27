<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Va antes que `users` (el nombre ordena `create_tenants` antes que `create_users`): cada usuario
     * pertenece a un tenant.
     */
    public function up(): void
    {
        // Organizaciones. Una sola base compartida: todo lo que pertenece a un tenant lleva tenant_id.
        Schema::create('tenants', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // Identificador legible para la ruta: /api/v1/tenants/{slug}/…
            $table->string('slug')->unique();
            $table->string('nombre');
            $table->string('estado')->default('activo');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
