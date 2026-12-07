<?php

namespace App\Console\Commands;

use App\Plans\PlanExecution;
use Illuminate\Console\Command;

/**
 * Vuelve a encolar las etapas que quedaron encoladas sin job: se marcó la etapa en la base, pero el job
 * no llegó a Redis (Redis no respondía, o el proceso murió justo después) o Redis lo perdió. Corre cada
 * minuto en cada empresa (routes/console.php):
 *
 *   php artisan tenants:run etapas:reencolar
 */
class RequeueStagesCommand extends Command
{
    protected $signature = 'etapas:reencolar';

    protected $description = 'Vuelve a encolar las etapas encoladas cuyo job se perdió';

    public function handle(PlanExecution $execution): int
    {
        $execution->requeueLost();

        return self::SUCCESS;
    }
}
