<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `permisos` se divide en `permisos_por_rol` y `permisos_por_usuario`, y un repositorio puede darse por
 * carpeta (`ruta`, vacía = todo) y nivel (`leer` o `escribir`). Lo que ya existía pasa con todo el
 * repositorio y `escribir`: nadie pierde acceso. SQL estándar por los CHECK y los índices parciales.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->create('permisos_por_rol', 'rol_id', 'roles');
        $this->create('permisos_por_usuario', 'user_id', 'users');
        foreach (['permisos_por_rol' => 'rol_id', 'permisos_por_usuario' => 'user_id'] as $table => $holder) {
            DB::statement("INSERT INTO {$table} (tenant_id, {$holder}, agente_id, repositorio_id, nivel, created_at, updated_at)
                SELECT tenant_id, {$holder}, agente_id, repositorio_id, CASE WHEN repositorio_id IS NULL THEN NULL ELSE 'escribir' END, created_at, updated_at
                FROM permisos WHERE {$holder} IS NOT NULL");
        }
        Schema::drop('permisos');
    }

    /** Vuelve a una tabla. Un permiso de una sola carpeta o de solo lectura no cabe en ella y se pierde: nunca se amplía. */
    public function down(): void
    {
        $id = $this->id();
        DB::statement(<<<SQL
            CREATE TABLE permisos (
                {$id},
                tenant_id varchar(26) NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                rol_id bigint NULL,
                user_id bigint NULL,
                agente_id bigint NULL,
                repositorio_id bigint NULL,
                created_at timestamp NULL,
                updated_at timestamp NULL,
                CONSTRAINT permisos_un_titular CHECK ((rol_id IS NULL) <> (user_id IS NULL)),
                CONSTRAINT permisos_un_recurso CHECK ((agente_id IS NULL) <> (repositorio_id IS NULL)),
                FOREIGN KEY (tenant_id, rol_id) REFERENCES roles (tenant_id, id) ON DELETE CASCADE,
                FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id) ON DELETE CASCADE,
                FOREIGN KEY (tenant_id, agente_id) REFERENCES agentes (tenant_id, id) ON DELETE CASCADE,
                FOREIGN KEY (tenant_id, repositorio_id) REFERENCES repositorios (tenant_id, id) ON DELETE CASCADE
            )
            SQL);
        foreach (['rol_id' => 'rol', 'user_id' => 'usuario'] as $holder => $h) {
            foreach (['agente_id' => 'agente', 'repositorio_id' => 'repositorio'] as $resource => $r) {
                DB::statement("CREATE UNIQUE INDEX permisos_{$h}_{$r}_unique ON permisos ({$holder}, {$resource}) WHERE {$holder} IS NOT NULL AND {$resource} IS NOT NULL");
            }
        }
        DB::statement('CREATE INDEX permisos_tenant_id_user_id_index ON permisos (tenant_id, user_id)');
        DB::statement('CREATE INDEX permisos_tenant_id_rol_id_index ON permisos (tenant_id, rol_id)');
        foreach (['permisos_por_rol' => 'rol_id', 'permisos_por_usuario' => 'user_id'] as $table => $holder) {
            DB::statement("INSERT INTO permisos (tenant_id, {$holder}, agente_id, repositorio_id, created_at, updated_at)
                SELECT tenant_id, {$holder}, agente_id, repositorio_id, created_at, updated_at
                FROM {$table} WHERE agente_id IS NOT NULL OR (ruta = '' AND nivel = 'escribir')");
            Schema::drop($table);
        }
    }

    private function create(string $table, string $holder, string $holders): void
    {
        $id = $this->id();
        DB::statement(<<<SQL
            CREATE TABLE {$table} (
                {$id},
                tenant_id varchar(26) NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                {$holder} bigint NOT NULL,
                agente_id bigint NULL,
                repositorio_id bigint NULL,
                ruta varchar(255) NOT NULL DEFAULT '',
                nivel varchar(10) NULL,
                created_at timestamp NULL,
                updated_at timestamp NULL,
                CONSTRAINT {$table}_un_recurso CHECK ((agente_id IS NULL) <> (repositorio_id IS NULL)),
                CONSTRAINT {$table}_nivel CHECK ((agente_id IS NOT NULL AND nivel IS NULL AND ruta = '') OR (repositorio_id IS NOT NULL AND nivel IS NOT NULL AND nivel IN ('leer', 'escribir'))),
                FOREIGN KEY (tenant_id, {$holder}) REFERENCES {$holders} (tenant_id, id) ON DELETE CASCADE,
                FOREIGN KEY (tenant_id, agente_id) REFERENCES agentes (tenant_id, id) ON DELETE CASCADE,
                FOREIGN KEY (tenant_id, repositorio_id) REFERENCES repositorios (tenant_id, id) ON DELETE CASCADE
            )
            SQL);
        DB::statement("CREATE UNIQUE INDEX {$table}_agente_unique ON {$table} ({$holder}, agente_id) WHERE agente_id IS NOT NULL");
        DB::statement("CREATE UNIQUE INDEX {$table}_repositorio_unique ON {$table} ({$holder}, repositorio_id, ruta) WHERE repositorio_id IS NOT NULL");
        DB::statement("CREATE INDEX {$table}_titular_index ON {$table} (tenant_id, {$holder})");
    }

    private function id(): string
    {
        return DB::getDriverName() === 'pgsql' ? 'id bigint generated by default as identity primary key' : 'id integer primary key autoincrement';
    }
};
