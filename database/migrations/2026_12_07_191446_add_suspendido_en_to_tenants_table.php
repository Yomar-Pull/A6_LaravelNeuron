<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cuándo se suspendió la empresa por última vez. Lo pone la base (un trigger), así queda aunque la
 * suspendan con SQL directo, donde no corre TenantObserver. EnsureActiveAccount rechaza los tokens
 * creados antes: ninguna sesión de antes de la suspensión vuelve a servir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->timestamp('suspendido_en', 6)->nullable()->after('estado');
        });

        // Las que ya están suspendidas: sus sesiones tampoco sirven al reactivarlas.
        DB::table('tenants')->where('estado', 'suspendido')->update(['suspendido_en' => now()]);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION marcar_suspension() RETURNS trigger AS $$
            BEGIN
                IF NEW.estado = 'suspendido' AND OLD.estado IS DISTINCT FROM 'suspendido' THEN
                    NEW.suspendido_en := now() AT TIME ZONE 'UTC';
                END IF;
                RETURN NEW;
            END
            $$ LANGUAGE plpgsql;

            CREATE OR REPLACE TRIGGER tenants_marcar_suspension
                BEFORE UPDATE OF estado ON tenants
                FOR EACH ROW EXECUTE FUNCTION marcar_suspension();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS tenants_marcar_suspension ON tenants; DROP FUNCTION IF EXISTS marcar_suspension();');

        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('suspendido_en');
        });
    }
};
