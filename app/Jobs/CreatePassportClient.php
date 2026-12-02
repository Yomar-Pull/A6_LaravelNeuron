<?php

namespace App\Jobs;

use Illuminate\Foundation\Queue\Queueable;
use Laravel\Passport\ClientRepository;
use Stancl\Tenancy\Contracts\TenantWithDatabase;

/**
 * Al crear una empresa, crea en su base el cliente de Passport que emite los tokens del login. Corre
 * después de CreateDatabase y MigrateDatabase (TenancyServiceProvider).
 */
class CreatePassportClient
{
    use Queueable;

    public function __construct(public TenantWithDatabase $tenant) {}

    public function handle(ClientRepository $clients): void
    {
        $this->tenant->run(fn () => $clients->createPersonalAccessGrantClient('api', 'users'));
    }
}
