<?php

namespace Database\Seeders;

use App\Models\Agent;
use App\Models\Repository;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Plans\PermissionCatalog;
use Illuminate\Database\Seeder;

/**
 * Dos empresas de prueba (contraseña de todos: `password`): demo y luis en "yomar", otro en
 * "otro-tenant". Crear la empresa crea su base; lo que va dentro de `run()` se guarda en ella.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (Tenant::query()->whereKey('yomar')->doesntExist()) {
            $this->createTenant('yomar', 'Yomar')->run($this->seedYomar(...));
        }
        if (Tenant::query()->whereKey('otro-tenant')->doesntExist()) {
            $this->createTenant('otro-tenant', 'Otro tenant')
                ->run(fn () => User::factory()->create(['name' => 'Otro Usuario', 'email' => 'otro@example.com']));
        }
    }

    /** `migrate:fresh` vacía la lista de empresas pero no borra sus bases: si quedó una, se borra antes. */
    private function createTenant(string $id, string $name): Tenant
    {
        $orphan = new Tenant(['id' => $id]);
        if ($orphan->database()->manager()->databaseExists($orphan->database()->getName())) {
            $orphan->database()->manager()->deleteDatabase($orphan);
        }

        return Tenant::create(['id' => $id, 'nombre' => $name]);
    }

    /**
     * El rol dev da el agente coder y el repo api; demo solo tiene el rol; luis además tiene
     * ese rol en el repo web (puede coder→api y coder→web). El agente revisor no lo tiene nadie.
     */
    private function seedYomar(): void
    {
        $demo = User::factory()->create(['name' => 'Demo User', 'email' => 'demo@example.com']);
        $luis = User::factory()->create(['name' => 'Luis', 'email' => 'luis@example.com']);

        $dev = Role::factory()->create(['name' => 'dev', 'label' => 'Desarrollo']);
        $coder = Agent::factory()->create(['slug' => 'coder', 'descripcion' => 'Implementa cambios de código y sus pruebas.']);
        Agent::factory()->create(['slug' => 'revisor', 'descripcion' => 'Revisa cambios sin modificarlos.']);
        $api = Repository::factory()->create(['slug' => 'api', 'github' => 'yomar/api', 'ruta_raiz' => '/repos/yomar/api']);
        $web = Repository::factory()->create(['slug' => 'web', 'github' => 'yomar/web', 'ruta_raiz' => '/repos/yomar/web']);

        $demo->roles()->attach($dev);
        $luis->roles()->attach($dev);

        $dev->allow(...array_keys(PermissionCatalog::PERMISSIONS));
        $dev->agents()->attach($coder);
        $dev->repositories()->attach($api);
        $luis->repositories()->attach($web, ['role_id' => $dev->id]);
    }
}
