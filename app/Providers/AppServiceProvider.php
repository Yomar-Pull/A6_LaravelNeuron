<?php

namespace App\Providers;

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
        // Sin OAuth por ahora: ni /oauth/* ni páginas; Passport solo emite y valida los tokens de la API.
        Passport::ignoreRoutes();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Con la empresa en la clave: el mismo email o id de usuario puede existir en varias.
        // Corre antes de validar: un email que no es texto (una lista) no entra en la clave, y la validación responde 422.
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)->by(tenant('id').'|'.(is_string($request->input('email')) ? $request->input('email') : '').'|'.$request->ip()));
        // POST /api/chat del frontend: 20 mensajes por minuto por usuario, como en el contrato de A5.
        RateLimiter::for('chat', fn (Request $request) => Limit::perMinute(20)->by(tenant('id').'|'.$request->user()?->getAuthIdentifier()));

        // Tokens del login por contraseña (POST /api/auth/login).
        Passport::personalAccessTokensExpireIn(now()->addHours(8));
    }
}
