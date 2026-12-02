<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * La petición del frontend no trae `X-Tenant` o ese tenant no existe. Se responde 404 TENANT_NOT_FOUND
 * (FrontendError): el login lo usa para decir "esa empresa no existe".
 */
final class TenantNotFound extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Esa empresa no existe.');
    }
}
