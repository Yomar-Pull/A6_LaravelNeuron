<?php

namespace App\Tenancy;

use LogicException;

/** Se intentó leer o escribir datos de un tenant sin saber de cuál: se falla en vez de mostrar todos. */
final class MissingTenantContext extends LogicException
{
    public function __construct()
    {
        parent::__construct('No hay tenant en el contexto: los datos de un tenant solo se consultan dentro de uno.');
    }
}
