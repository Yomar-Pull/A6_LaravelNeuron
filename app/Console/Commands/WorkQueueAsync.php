<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\WorkerOptions;
use Throwable;

use function Amp\async;
use function Amp\delay;

/**
 * Un worker que corre muchos jobs a la vez en un solo proceso, cada uno en su fiber. Sirve para jobs
 * que pasan casi todo el tiempo esperando al modelo (con AGENT_HTTP_CLIENT=amp): mientras uno espera,
 * los demás avanzan. Un job que bloquea (git, tests, comandos) frena a todos los del proceso.
 *
 * Cada job pasa por Worker::process(), así se respetan los mismos reintentos, `release()` y `failed()`
 * que con `queue:work`. Lo que no hace es cortar un job por timeout.
 */
class WorkQueueAsync extends Command
{
    protected $signature = 'queue:work-async
        {connection? : Conexión de la cola}
        {--queue=default : Cola de la que toma los jobs}
        {--concurrency=100 : Jobs a la vez en este proceso}
        {--sleep=1 : Segundos de espera cuando la cola está vacía}
        {--max-time=0 : Segundos que corre antes de terminar (0: sin límite)}
        {--stop-when-empty : Termina cuando la cola está vacía y no queda ningún job corriendo}';
    protected $description = 'Corre muchos jobs de la cola a la vez en un solo proceso (fibers con Amp)';
    public function handle(QueueManager $queues): int
    {
        $connection = $this->argument('connection') ?? config('queue.default');
        $queue = $queues->connection($connection);
        $worker = $this->laravel->make('queue.worker');
        $options = new WorkerOptions(name: 'async', sleep: (int) $this->option('sleep'));
        $limit = max(1, (int) $this->option('concurrency'));
        $deadline = (int) $this->option('max-time') > 0 ? time() + (int) $this->option('max-time') : null;
        $running = 0;

        while ($deadline === null || time() < $deadline) {
            if ($running >= $limit) {
                delay(0.05);

                continue;
            }
            $job = $queue->pop($this->option('queue'));
            if ($job === null) {
                if ($this->option('stop-when-empty') && $running === 0) {
                    break;
                }
                delay((float) $this->option('sleep'));

                continue;
            }
            $running++;
            async(function () use ($worker, $connection, $job, $options, &$running): void {
                try {
                    $worker->process($connection, $job, $options);
                } catch (Throwable $exception) {
                    // process() ya marcó el reintento o el fallo y vuelve a lanzar: se reporta como en
                    // queue:work. Sin esto, la excepción de un job tumba el proceso con todos los demás.
                    report($exception);
                } finally {
                    $running--;
                }
            });
        }
        while ($running > 0) {
            delay(0.1);
        }

        return self::SUCCESS;
    }
}
