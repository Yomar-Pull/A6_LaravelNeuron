<?php

namespace App\Neuron\Providers;

use App\Neuron\Exceptions\ConversationError;
use Closure;
use Generator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use NeuronAI\Exceptions\HttpException;
use NeuronAI\Exceptions\ProviderException;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Router\RouterProvider;
use Throwable;

/**
 * El router oficial de NeuronAI con las claves de un usuario: prueba una tras otra, y en streaming solo
 * cambia si todavía no se entregó nada. Aquí solo está lo que el router no sabe de nuestras claves:
 *
 * - 401 o 403: la clave está mal. Se marca inválida (no se usa hasta reemplazarla) y sigue la siguiente.
 * - También se cambia con 408, 409, 425 o un error del proveedor; el router ya lo hace con red caída, 429
 *   y 5xx. Otro 4xx no cambia: el pedido está mal y fallaría igual con otra clave. Salvo el 400 de
 *   Gemini por un historial que empezó con otro proveedor (sin `thought_signature`): otro sí lo acepta.
 * - Si el usuario detuvo la respuesta, no se llama a ninguna clave más.
 * - Una clave que falló queda en pausa un rato (`agent.key_pause_seconds`): se prueba última, así las
 *   llamadas siguientes no la esperan de nuevo. También si se cortó a mitad de respuesta: esa respuesta
 *   ya no se puede cambiar de clave, pero el reintento de la etapa empieza por otra.
 * - El chat y la etapa avisan que respondió otra clave, con su modelo.
 *
 * Cada proveedor se registra con el id de su clave. Solo recibe las de un usuario (AiProviders).
 */
final class KeyRouter extends RouterProvider
{
    private const PAUSED = 'ia:clave-en-pausa:';

    /** El id de la clave que se está usando, o de la última que se usó. */
    private ?string $keyId = null;

    /**
     * @param  Closure(int): void  $rejected  marca inválida la clave de ese id
     * @param  (Closure(): bool)|null  $shouldStop  si el usuario detuvo la respuesta
     */
    public function __construct(private readonly Closure $rejected, private readonly ?Closure $shouldStop = null) {}

    /** Si la última llamada la respondió una clave de respaldo (la primera falló). */
    public function answeredByBackup(): bool
    {
        return $this->keyId !== null && $this->keyId !== $this->fallbackOrder[0];
    }

    /** El router pasa por aquí antes de llamar a cada clave. */
    protected function prepare(string $name): AIProviderInterface
    {
        if ($this->stopped()) {
            throw ConversationError::stopped();
        }
        $this->keyId = $name;

        return parent::prepare($name);
    }

    /** Las claves en pausa van al final: se prueban solo si las demás también fallan. */
    protected function candidates(string $method, array $messages): array
    {
        $paused = [];
        $ready = [];
        foreach (parent::candidates($method, $messages) as $name) {
            if (Cache::has(self::PAUSED.$name)) {
                $paused[] = $name;
            } else {
                $ready[] = $name;
            }
        }

        return [...$ready, ...$paused];
    }

    protected function replay(Generator $primed): Generator
    {
        if ($this->answeredByBackup()) {
            yield new KeySwitchChunk($this->getModel());
        }

        try {
            return yield from parent::replay($primed);
        } catch (Throwable $e) {
            // Cortada a mitad de respuesta: no se cambia de clave, pero queda registrada y en pausa.
            $this->canFallback($e);
            throw $e;
        }
    }

    protected function canFallback(Throwable $e): bool
    {
        if ($this->stopped()) {
            return false;
        }
        $status = $e instanceof HttpException ? $e->response?->statusCode : null;
        if (in_array($status, [401, 403], true)) {
            ($this->rejected)((int) $this->keyId);
        }
        // Gemini exige la firma que él mismo pone en cada llamada a herramienta: rechaza con 400 un historial
        // que empezó con otro proveedor. La clave está bien (no se pausa); otro proveedor sí lo acepta.
        if ($status === 400 && str_contains((string) $e->response?->body, 'thought_signature')) {
            Log::warning('El proveedor de IA no acepta el historial de otro proveedor; se prueba la siguiente clave del usuario.', [
                'clave_id' => (int) $this->keyId,
                'estado_http' => $status,
                'error' => $e::class,
            ]);

            return true;
        }
        $next = in_array($status, [401, 403, 408, 409, 425], true)
            || $e instanceof ProviderException
            || parent::canFallback($e);
        if ($next) {
            Cache::put(self::PAUSED.$this->keyId, true, (int) config('agent.key_pause_seconds'));
            // Sin el mensaje: el cuerpo de la respuesta del proveedor puede repetir datos del pedido.
            Log::warning('El proveedor de IA falló; se prueba la siguiente clave del usuario.', [
                'clave_id' => (int) $this->keyId,
                'estado_http' => $status,
                'error' => $e::class,
            ]);
        }

        return $next;
    }

    private function stopped(): bool
    {
        return $this->shouldStop !== null && ($this->shouldStop)();
    }
}
