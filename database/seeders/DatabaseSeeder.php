<?php

namespace Database\Seeders;

use App\Models\Agent;
use App\Models\Repository;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserPermission;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Laravel\Passport\ClientRepository;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Dos tenants para probar el aislamiento (contraseña de todos: `password`): demo y luis en
     * "yomar", otro en "otro-tenant". Cada cuenta es de un solo tenant.
     */
    public function run(): void
    {
        $yomar = Tenant::factory()->create(['slug' => 'yomar', 'nombre' => 'Yomar']);
        $otro = Tenant::factory()->create(['slug' => 'otro-tenant', 'nombre' => 'Otro tenant']);

        $demo = User::factory()->for($yomar)->create(['name' => 'Demo User', 'email' => 'demo@example.com']);
        $luis = User::factory()->for($yomar)->create(['name' => 'Luis', 'email' => 'luis@example.com']);
        User::factory()->for($otro)->create(['name' => 'Otro Usuario', 'email' => 'otro@example.com']);

        $this->seedPermissions($yomar, $demo, $luis);

        // Cliente de los tokens personales que emite POST /api/v1/auth/login.
        app(ClientRepository::class)->createPersonalAccessGrantClient('api');
    }

    /**
     * T04 en "yomar": el rol dev da el agente coder y el repo api; demo solo tiene el rol; luis tiene el
     * rol y además el repo web directo (puede coder→api y coder→web). El agente revisor no lo tiene nadie.
     */
    private function seedPermissions(Tenant $tenant, User $demo, User $luis): void
    {
        $dev = Role::factory()->for($tenant)->create(['slug' => 'dev', 'nombre' => 'Desarrollo']);
        $coder = Agent::factory()->for($tenant)->create(['slug' => 'coder', 'descripcion' => 'Implementa cambios de código y sus pruebas.']);
        Agent::factory()->for($tenant)->create(['slug' => 'revisor', 'descripcion' => 'Revisa cambios sin modificarlos.']);
        $api = Repository::factory()->for($tenant)->create(['slug' => 'api', 'github' => 'yomar/api', 'ruta_raiz' => '/repos/yomar/api']);
        $web = Repository::factory()->for($tenant)->create(['slug' => 'web', 'github' => 'yomar/web', 'ruta_raiz' => '/repos/yomar/web']);

        $demo->roles()->attach($dev);
        $luis->roles()->attach($dev);

        // Sin eventos de modelo (WithoutModelEvents) el tenant no se toma del contexto: va explícito.
        RolePermission::forceCreate(['tenant_id' => $tenant->id, 'rol_id' => $dev->id, 'agente_id' => $coder->id]);
        RolePermission::forceCreate(['tenant_id' => $tenant->id, 'rol_id' => $dev->id, 'repositorio_id' => $api->id, 'nivel' => 'escribir']);
        UserPermission::forceCreate(['tenant_id' => $tenant->id, 'user_id' => $luis->id, 'repositorio_id' => $web->id, 'nivel' => 'escribir']);
    }
}
