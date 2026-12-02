<?php

namespace Tests\Concerns;

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Para los tests que crean empresas de verdad, cada una con su base en PostgreSQL.
 *
 * No se usa RefreshDatabase: envuelve el test en una transacción y PostgreSQL no permite crear bases
 * dentro de una. La base central se migra una vez por proceso y, al terminar cada test, se borran las
 * empresas que creó (y con ellas sus bases).
 */
trait InteractsWithTenants
{
    private static bool $centralDatabaseReady = false;

    protected function setUpInteractsWithTenants(): void
    {
        if (! self::$centralDatabaseReady) {
            $this->dropLeftoverTenantDatabases();
            $this->artisan('migrate:fresh');
            self::$centralDatabaseReady = true;
        }
    }

    protected function tearDownInteractsWithTenants(): void
    {
        tenancy()->end();

        // Borrar la empresa borra su base (TenancyServiceProvider).
        Tenant::all()->each->delete();
    }

    protected function createTenant(string $id): Tenant
    {
        return Tenant::factory()->create(['id' => $id]);
    }

    /** El test trabaja en la base de esta empresa y sus peticiones la envían en `X-Tenant`. */
    protected function enterTenant(Tenant $tenant): Tenant
    {
        tenancy()->initialize($tenant);
        $this->withHeader('X-Tenant', $tenant->id);

        return $tenant;
    }

    /** Las empresas del seeder; el test queda dentro de "yomar". */
    protected function seedAndEnterYomar(): Tenant
    {
        $this->seed();

        return $this->enterTenant(Tenant::query()->findOrFail('yomar'));
    }

    /** Las bases que dejó una corrida interrumpida. */
    private function dropLeftoverTenantDatabases(): void
    {
        $databases = DB::select('select datname from pg_database where datname like ?', [config('tenancy.database.prefix').'%']);

        foreach ($databases as $database) {
            DB::statement("drop database if exists \"{$database->datname}\" with (force)");
        }
    }
}
