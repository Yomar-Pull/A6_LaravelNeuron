<?php

namespace App\Neuron\Providers;

use App\Neuron\Exceptions\ConversationError;
use Closure;
use Generator;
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
 *   y 5xx. Otro 4xx no cambia: el pedido está mal y fallaría igual con otra clave.
 * - Si el usuario detuvo la respuesta, no se llama a ninguna clave más.
 * - El chat avisa que cambió de clave.
 *
 * Cada proveedor se registra con el id de su clave. Solo recibe las de un usuario (AiProviders).
 */
final class KeyRouter extends RouterProvider
{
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

    protected function replay(Generator $primed): Generator
    {
        if ($this->answeredByBackup()) {
            yield new KeySwitchChunk;
        }

        return yield from parent::replay($primed);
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
        $next = in_array($status, [401, 403, 408, 409, 425], true)
            || $e instanceof ProviderException
            || parent::canFallback($e);
        if ($next) {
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
