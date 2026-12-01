<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\HorizonApplicationServiceProvider;

/**
 * El dashboard de Horizon (/horizon) solo se abre en local. La API no tiene sesión web, así que fuera
 * de local nadie pasa el gate hasta que se decida cómo entra un administrador.
 */
class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    protected function gate(): void
    {
        Gate::define('viewHorizon', fn ($user = null) => false);
    }
}
