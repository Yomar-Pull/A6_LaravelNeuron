<?php

namespace App\Neuron\Providers;

use Closure;
use NeuronAI\HttpClient\Curl\CurlHttpClient;
use NeuronAI\HttpClient\HttpRequest;
use NeuronAI\HttpClient\StreamInterface;

/**
 * El cliente HTTP de NeuronAI, pero corta la llamada si el usuario la detuvo o si un stream pasa
 * demasiado tiempo sin recibir nada. curl llama a esta revisión también mientras espera en silencio.
 */
final class AiHttpClient extends CurlHttpClient
{
    private bool $streaming = false;

    /** @param  (Closure(): bool)|null  $shouldStop */
    public function __construct(private readonly int $silenceSeconds, private readonly ?Closure $shouldStop = null)
    {
        parent::__construct();
    }

    public function stream(HttpRequest $request): StreamInterface
    {
        $this->streaming = true;
        try {
            return parent::stream($request);
        } finally {
            $this->streaming = false;
        }
    }

    /** @return array<int, mixed> */
    protected function buildOptions(HttpRequest $request): array
    {
        $silence = $this->streaming ? $this->silenceSeconds : null;
        $shouldStop = $this->shouldStop;
        $received = 0;
        $lastByte = $lastCheck = microtime(true);

        return [
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => static function ($handle, int $total, int $bytes) use ($silence, $shouldStop, &$received, &$lastByte, &$lastCheck): int {
                $now = microtime(true);
                if ($bytes !== $received) {
                    [$received, $lastByte] = [$bytes, $now];
                }
                if ($now - $lastCheck >= 0.5) {
                    $lastCheck = $now;
                    if ($shouldStop !== null && $shouldStop()) {
                        return 1;
                    }
                }

                return $silence !== null && $now - $lastByte >= $silence ? 1 : 0;
            },
        ] + parent::buildOptions($request);
    }
}
