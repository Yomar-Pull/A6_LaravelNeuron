<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Las empresas, en la base central (stancl/tenancy). Los datos de cada una están en su propia base:
     * database/migrations/tenant.
     */
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            // El nombre corto de la empresa (yomar): es lo que viaja en X-Tenant y el nombre de su base.
            $table->string('id')->primary();
            $table->string('nombre');
            $table->string('estado')->default('activo');
            $table->timestamps();
            // Lo que stancl guarda de cada empresa.
            $table->json('data')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
