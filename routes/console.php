<?php

use Illuminate\Support\Facades\Schedule;

// En la base de cada empresa, borra los tokens de la API revocados y los que caducaron hace más de un día.
Schedule::command('tenants:run passport:purge --option=hours=24')->daily();
// En cada empresa, vuelve a encolar las etapas encoladas cuyo job se perdió antes de llegar a Redis.
Schedule::command('tenants:run etapas:reencolar')->everyMinute()->withoutOverlapping();
// Las métricas del panel de Horizon: sin esto, su pestaña Metrics queda vacía.
Schedule::command('horizon:snapshot')->everyFiveMinutes();
// Borra de la base central los jobs fallidos de hace más de una semana, lo mismo que Horizon conserva en Redis (trim.failed).
Schedule::command('queue:prune-failed --hours=168')->daily();

// Quien suspendieron directo en la base (sin pasar por la app): cierra sus sesiones y detiene su trabajo.
Schedule::command('cuentas:cerrar-suspendidas')->everyMinute()->withoutOverlapping();
