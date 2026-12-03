<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;
use Throwable;

/**
 * Un error que el usuario provoca al usar la app y que la API le explica: lleva su estado HTTP, su
 * código (el frontend traduce por él) y un mensaje para el usuario. No es un fallo nuestro, así que
 * Laravel no lo reporta (ShouldntReport); ApiError lo convierte en la respuesta.
 */
abstract class ExpectedError extends RuntimeException implements ShouldntReport
{
    /** @param  array<string, mixed>|null  $details */
    final protected function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly ?array $details = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
