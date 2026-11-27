<?php

namespace App\Models\Concerns;

use App\Models\Tenant;
use App\Tenancy\MissingTenantContext;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Para los modelos con `tenant_id`: las consultas solo ven el tenant del contexto y los registros
 * nuevos lo toman de él. Así ningún controlador, job ni herramienta depende de acordarse de filtrar.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (self $model): void {
            $context = app(TenantContext::class);

            if ($model->tenant_id === null) {
                $model->tenant_id = $context->has() ? $context->id() : throw new MissingTenantContext;
            } elseif ($context->has() && $model->tenant_id !== $context->id()) {
                throw new LogicException('No se puede escribir en un tenant distinto al del contexto.');
            }
        });
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** Consulta sin el filtro de tenant: solo para tareas de sistema y tests, nunca con datos de una petición. */
    public static function withoutTenantScope(): Builder
    {
        return static::withoutGlobalScope(TenantScope::class);
    }
}
