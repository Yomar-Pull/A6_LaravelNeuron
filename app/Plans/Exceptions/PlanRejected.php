<?php

namespace App\Plans\Exceptions;

use RuntimeException;

/** El plan no se registra: el código y los detalles vuelven al modelo para que lo corrija. */
final class PlanRejected extends RuntimeException
{
    /** @param  array<string, mixed>|null  $details */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly ?array $details = null,
    ) {
        parent::__construct($message);
    }
}
