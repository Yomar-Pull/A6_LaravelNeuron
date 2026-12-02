<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\ClientRepository;

/**
 * Lo que toda empresa necesita al crearse. stancl lo ejecuta en su base (SeedDatabase en
 * TenancyServiceProvider, o `tenants:seed`): el cliente de Passport que emite los tokens del login.
 */
class TenantDatabaseSeeder extends Seeder
{
    public function run(ClientRepository $clients): void
    {
        // `tenants:seed` se puede repetir: no se crea un segundo cliente.
        if (DB::table('oauth_clients')->doesntExist()) {
            $clients->createPersonalAccessGrantClient('api', 'users');
        }
    }
}
