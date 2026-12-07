<?php

namespace Tests\Concerns;

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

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

    /** @var list<array<string, mixed>> el catálogo de IA como lo deja la migración: es de la base central y no se borra con la empresa */
    private static array $aiProviders = [];

    protected function setUpInteractsWithTenants(): void
    {
        if (! self::$centralDatabaseReady) {
            $this->dropLeftoverTenantDatabases();
            $this->artisan('migrate:fresh');
            self::$aiProviders = DB::table('proveedores_ia')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
            self::$centralDatabaseReady = true;
        }
    }

    protected function tearDownInteractsWithTenants(): void
    {
        tenancy()->end();
        DB::table('proveedores_ia')->delete();
        DB::table('proveedores_ia')->insert(self::$aiProviders);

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

    /**
     * Una carpeta nueva dentro de la de repositorios de esa empresa (`agent.repositories`), la única donde
     * sus etapas leen. Se borra al terminar el test.
     */
    protected function repositoriesFolder(string $tenant = 'yomar'): string
    {
        $folder = config('agent.repositories')."/{$tenant}/".Str::lower(Str::random(8));
        File::makeDirectory($folder, recursive: true);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($folder));

        return $folder;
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
