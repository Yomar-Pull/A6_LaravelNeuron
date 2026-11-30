<?php

namespace App\Services\Agent\Tools;

use NeuronAI\Tools\Toolkits\FileSystem\BashTool;

use function Amp\delay;

/**
 * El BashTool de NeuronAI (comandos, con su carpeta permitida, timeout y límite de salida), pero sin
 * bloquear el proceso mientras el comando corre. El original espera con usleep(), que congela a todos
 * los agentes del worker asíncrono; aquí la espera es delay() de Amp, que solo pausa el fiber de este
 * agente. Fuera de un worker asíncrono se comporta igual que el original.
 *
 * Depende de BashTool::wait(), un método protegido de NeuronAI: un cambio ahí en una versión nueva lo
 * rompe, y lo detecta la prueba de comandos en paralelo.
 */
final class NonBlockingBashTool extends BashTool
{
    /**
     * @param  resource  $process
     * @param  resource  $pipe
     * @return array{string, int|null}
     */
    protected function wait(mixed $process, mixed $pipe): array
    {
        stream_set_blocking($pipe, false);
        $deadline = microtime(true) + $this->timeout;
        $output = '';
        while (true) {
            $status = proc_get_status($process);
            $room = max(0, $this->outputLimit + 1 - strlen($output));
            $output .= substr((string) stream_get_contents($pipe, max($room, self::READ_BYTES)), 0, $room);
            if (! $status['running']) {
                return [$output, $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode']];
            }
            if (microtime(true) >= $deadline) {
                proc_terminate($process, self::SIGKILL);

                return [$output, null];
            }
            delay(0.01);
        }
    }
}
