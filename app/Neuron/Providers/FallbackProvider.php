<?php

namespace App\Neuron\Providers;

use App\Neuron\Exceptions\ConversationError;
use Closure;
use Generator;
use Illuminate\Support\Facades\Log;
use LogicException;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\SystemMessage;
use NeuronAI\Exceptions\HttpException;
use NeuronAI\Exceptions\ProviderException;
use NeuronAI\HttpClient\HttpClientInterface;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Providers\ProviderResponse;
use Throwable;

/**
 * Las claves de IA de un usuario como un solo proveedor: cada llamada prueba sus claves en orden y pasa
 * a la siguiente si el proveedor falla. Si la primera se recupera, la llamada siguiente vuelve a usarla.
 *
 * - Red caída, timeout, 408, 409, 425, 429, 5xx (529 = sobrecargado) o un error del proveedor a mitad
 *   del stream → la siguiente clave.
 * - 401 o 403 → la clave está mal: se marca inválida (no se vuelve a usar hasta reemplazarla) y la siguiente.
 * - Cualquier otro 4xx → el pedido mismo está mal y fallaría igual con otra clave: el error sigue.
 * - En streaming solo se pasa a otra clave si todavía no se entregó nada: después, el cliente ya
 *   recibió parte de una respuesta y otra la duplicaría.
 *
 * Solo recibe las claves de un usuario (AiProviders): nunca puede pasar a la de otro.
 */
final class FallbackProvider implements AIProviderInterface
{
    /** La clave que respondió la última llamada, para getModel(). */
    private int $current = 0;
    /**
     * @param  non-empty-list<array{int, AIProviderInterface}>  $providers  [id de la clave, su proveedor], en orden
     * @param  Closure(int): void  $rejected  marca inválida la clave de ese id
     * @param  (Closure(): bool)|null  $shouldStop  si el usuario detuvo la respuesta: no se prueba otra clave
     */
    public function __construct(private array $providers, private readonly Closure $rejected, private readonly ?Closure $shouldStop = null)
    {
        if ($providers === []) {
            throw new LogicException('FallbackProvider necesita al menos una clave.');
        }
    }
    public function getModel(): string
    {
        return $this->providers[$this->current][1]->getModel();
    }
    /** Si la última llamada la respondió una clave de respaldo (la primera falló). */
    public function answeredByBackup(): bool
    {
        return $this->current > 0;
    }
    public function systemPrompt(SystemMessage|string|null $prompt): AIProviderInterface
    {
        foreach ($this->providers as [, $provider]) {
            $provider->systemPrompt($prompt);
        }

        return $this;
    }
    public function setTools(array $tools): AIProviderInterface
    {
        foreach ($this->providers as [, $provider]) {
            $provider->setTools($tools);
        }

        return $this;
    }
    public function setHttpClient(HttpClientInterface $client): AIProviderInterface
    {
        foreach ($this->providers as [, $provider]) {
            $provider->setHttpClient($client);
        }

        return $this;
    }
    public function chat(Message ...$messages): ProviderResponse
    {
        return $this->attempt(fn (AIProviderInterface $provider) => $provider->chat(...$messages));
    }
    public function structured(array|Message $messages, string $class, array $response_schema): ProviderResponse
    {
        return $this->attempt(fn (AIProviderInterface $provider) => $provider->structured($messages, $class, $response_schema));
    }
    public function stream(Message ...$messages): Generator
    {
        $failure = null;
        foreach ($this->providers as $index => [$keyId, $provider]) {
            if ($this->shouldStop !== null && ($this->shouldStop)()) {
                throw ConversationError::stopped();
            }
            if ($failure !== null) {
                yield new KeySwitchChunk;
            }
            $delivered = false;
            try {
                $chunks = $provider->stream(...$messages);
                foreach ($chunks as $chunk) {
                    $delivered = true;
                    yield $chunk;
                }
                $this->current = $index;

                return $chunks->getReturn();
            } catch (Throwable $exception) {
                if ($delivered || ! $this->canTryNext($exception, $keyId)) {
                    throw $exception;
                }
                $failure = $exception;
            }
        }

        throw $failure;
    }
    /**
     * @param  Closure(AIProviderInterface): ProviderResponse  $call
     */
    private function attempt(Closure $call): ProviderResponse
    {
        $failure = null;
        foreach ($this->providers as $index => [$keyId, $provider]) {
            try {
                $response = $call($provider);
                $this->current = $index;

                return $response;
            } catch (Throwable $exception) {
                if (! $this->canTryNext($exception, $keyId)) {
                    throw $exception;
                }
                $failure = $exception;
            }
        }

        throw $failure;
    }
    /** Si el error es del proveedor o de la clave (vale probar otra) o del pedido (fallaría igual). */
    private function canTryNext(Throwable $exception, int $keyId): bool
    {
        if ($this->shouldStop !== null && ($this->shouldStop)()) {
            return false;
        }
        $status = $exception instanceof HttpException ? $exception->response?->statusCode : null;
        if (in_array($status, [401, 403], true)) {
            ($this->rejected)($keyId);
        }
        $next = match (true) {
            $exception instanceof HttpException => $status === null
                || in_array($status, [401, 403, 408, 409, 425, 429], true)
                || $status >= 500,
            $exception instanceof ProviderException => true,
            default => false,
        };
        if ($next) {
            // Sin el mensaje: el cuerpo de la respuesta del proveedor puede repetir datos del pedido.
            Log::warning('El proveedor de IA falló; se prueba la siguiente clave del usuario.', [
                'clave_id' => $keyId,
                'estado_http' => $status,
                'error' => $exception::class,
            ]);
        }

        return $next;
    }
}
