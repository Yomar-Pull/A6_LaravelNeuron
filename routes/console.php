<?php

use Illuminate\Support\Facades\Schedule;

// En la base de cada empresa, borra los tokens de la API revocados y los que caducaron hace más de un día.
Schedule::command('tenants:run passport:purge --option=hours=24')->daily();
