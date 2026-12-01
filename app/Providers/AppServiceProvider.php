<?php

namespace App\Providers;

use App\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Un tenant por petición (o por trabajo en cola), nunca compartido entre ellas.
        $this->app->scoped(TenantContext::class);

        // Sin OAuth por ahora: ni /oauth/* ni páginas; Passport solo emite y valida los tokens de la API.
        Passport::ignoreRoutes();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)->by($request->input('email').'|'.$request->ip()));
        // POST /api/chat del frontend: 20 mensajes por minuto por usuario, como en el contrato de A5.
        RateLimiter::for('chat', fn (Request $request) => Limit::perMinute(20)->by((string) $request->user()?->getAuthIdentifier()));

        // Tokens del login por contraseña (POST /api/v1/auth/login).
        Passport::personalAccessTokensExpireIn(now()->addHours(8));
    }
}
