<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// En la base de cada empresa, borra los tokens de la API revocados y los que caducaron hace más de un día.
Schedule::command('tenants:run passport:purge --option=hours=24')->daily();
