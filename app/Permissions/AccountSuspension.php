<?php

namespace App\Permissions;

use App\Enums\PlanStatus;
use App\Enums\TenantStatus;
use App\Enums\UserStatus;
use App\Exceptions\AccountSuspended;
use App\Models\Conversation;
use App\Models\ExecutionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Neuron\StopSignal;
use App\Plans\Exceptions\PlanError;
use App\Plans\PlanExecution;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\Passport;
use Throwable;

/**
 * Lo que pasa al suspender a un usuario (o a su empresa): se cierran todas sus sesiones, en todos sus
 * dispositivos, y se detiene lo que tenga corriendo (la respuesta del chat y sus planes), así no se sigue
 * gastando su clave. Aunque lo reactiven, tendrá que iniciar sesión otra vez.
 */
final readonly class AccountSuspension
{
    public function __construct(private PlanExecution $execution) {}

    /**
     * Lo que cargó la petición al empezar puede estar viejo: un chat o una aprobación que pasó el control
     * de EnsureActiveAccount justo antes de la suspensión. Quien empieza un turno borra su pedido de
     * detener y después llama a esto: o ve la suspensión aquí, o cutOff() pide detenerlo después del
     * borrado y el turno lo ve.
     *
     * @throws AccountSuspended
     */
    public static function ensureStillActive(User $user): void
    {
        $fresh = $user->fresh() ?? $user;
        $tenantActive = Tenant::query()->find(tenant('id'))?->estado === TenantStatus::Active;
        if ($fresh->estado !== UserStatus::Active || ! $tenantActive) {
            throw AccountSuspended::of($fresh);
        }
    }

    public function cutOff(User $user): void
    {
        $this->close($user->tokens()->getQuery(), $user->conversations()->pluck('id')->all(), $user->id);
    }

    /**
     * Toda la empresa de una vez (la que está abierta con stancl): las sesiones con un solo update, sin
     * recorrer a sus usuarios uno por uno, así una empresa grande no deja a nadie a medias.
     */
    public function cutOffEveryone(): void
    {
        $this->close(Passport::token()->newQuery(), Conversation::query()->pluck('id')->all(), 'todos');
    }

    /**
     * Un plan que no se pudo cancelar no frena a los demás: se reporta y el scheduler lo intenta otra vez
     * al minuto siguiente (cuentas:cerrar-suspendidas).
     *
     * @param  Builder<Model>  $tokens
     * @param  list<string>  $conversations
     */
    private function close(Builder $tokens, array $conversations, int|string $users): void
    {
        $sessions = $tokens->where('revoked', false)->update(['revoked' => true]);
        StopSignal::requestMany($conversations);
        $plans = ExecutionPlan::query()->whereIn('conversacion_id', $conversations)->where('estado', PlanStatus::Running)->get();
        $cancelled = 0;
        foreach ($plans as $plan) {
            try {
                $this->execution->cancel($plan);
                $cancelled++;
            } catch (PlanError) {
                // Terminó justo ahora: ya no hay nada que detener.
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        Log::info('Cuenta suspendida: sesiones cerradas y trabajo detenido', [
            'tenant' => tenant('id'),
            'usuario' => $users,
            'sesiones' => $sessions,
            'planes_cancelados' => $cancelled,
        ]);
    }
}
