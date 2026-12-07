<?php

use Illuminate\Support\Facades\Schedule;

// En la base de cada empresa, borra los tokens de la API revocados y los que caducaron hace más de un día.
Schedule::command('tenants:run passport:purge --option=hours=24')->daily();

// Quien suspendieron directo en la base (sin pasar por la app): cierra sus sesiones y detiene su trabajo.
Schedule::command('cuentas:cerrar-suspendidas')->everyMinute()->withoutOverlapping();
