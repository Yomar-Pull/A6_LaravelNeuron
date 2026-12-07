<?php

namespace App\Models;

use App\Enums\TenantStatus;
use App\Observers\TenantObserver;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Database\Concerns\HasDatabase;
use Stancl\Tenancy\Database\Models\Tenant as BaseTenant;

/**
 * Una empresa (stancl/tenancy): crearla crea su base de datos y borrarla la borra. Para quitarle el
 * acceso sin perder sus datos se suspende (`estado`).
 */
#[ObservedBy(TenantObserver::class)]
class Tenant extends BaseTenant implements TenantWithDatabase
{
    /** @use HasFactory<TenantFactory> */
    use HasDatabase, HasFactory;

    /** Igual que el valor por defecto de la base, para que una empresa recién creada ya lo tenga. */
    protected $attributes = ['estado' => 'activo'];

    /** @return list<string> las columnas de verdad; el resto stancl lo guarda en `data` */
    public static function getCustomColumns(): array
    {
        return ['id', 'nombre', 'estado', 'suspendido_en'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['estado' => TenantStatus::class, 'suspendido_en' => 'datetime'];
    }
}
