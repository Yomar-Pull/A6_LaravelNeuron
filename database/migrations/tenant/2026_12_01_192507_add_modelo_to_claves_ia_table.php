<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Cada clave puede elegir su modelo; vacío, usa el de su proveedor en el catálogo (proveedores_ia). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('claves_ia', function (Blueprint $table) {
            $table->string('modelo', 200)->nullable()->after('url');
        });
    }

    public function down(): void
    {
        Schema::table('claves_ia', function (Blueprint $table) {
            $table->dropColumn('modelo');
        });
    }
};
