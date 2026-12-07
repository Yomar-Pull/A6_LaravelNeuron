<?php

namespace App\Console\Commands;

use App\Enums\PlanStatus;
use App\Enums\TenantStatus;
use App\Enums\UserStatus;
use App\Models\ExecutionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Permissions\AccountSuspension;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Lo que la app hace al suspender (AccountSuspension), para quien suspendieron directo en la base o con un
 * update masivo, donde no corren los observers: revoca sus sesiones, cancela sus planes y detiene su chat.
 * El scheduler lo corre cada minuto; solo toca a los suspendidos que todavía tienen algo abierto.
 *
 *   php artisan cuentas:cerrar-suspendidas
 */
class CutOffSuspendedAccountsCommand extends Command
{
    protected $signature = 'cuentas:cerrar-suspendidas';

    protected $description = 'Cierra las sesiones y detiene el trabajo de las cuentas y empresas suspendidas';

    public function handle(AccountSuspension $suspension): int
    {
        Tenant::query()->each(fn (Tenant $tenant) => $tenant->run(function () use ($tenant, $suspension) {
            if ($tenant->estado === TenantStatus::Suspended) {
                if ($this->withOpenWork(User::query())->exists()) {
                    $suspension->cutOffEveryone();
                }

                return;
            }
            $this->withOpenWork(User::query()->where('estado', UserStatus::Suspended))
                ->each(fn (User $user) => $suspension->cutOff($user));
        }));

        return self::SUCCESS;
    }

    /**
     * Con alguna sesión sin revocar o algún plan corriendo.
     *
     * @param  Builder<User>  $users
     * @return Builder<User>
     */
    private function withOpenWork(Builder $users): Builder
    {
        return $users->where(fn (Builder $open) => $open
            ->whereHas('tokens', fn (Builder $tokens) => $tokens->where('revoked', false))
            ->orWhereIn('id', ExecutionPlan::query()
                ->join('conversaciones', 'conversaciones.id', '=', 'planes_ejecucion.conversacion_id')
                ->where('planes_ejecucion.estado', PlanStatus::Running)
                ->select('conversaciones.user_id')));
    }
}
