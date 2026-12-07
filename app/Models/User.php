<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\TenantStatus;
use App\Enums\UserStatus;
use App\Observers\UserObserver;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
#[ObservedBy(UserObserver::class)]
class User extends Authenticatable implements OAuthenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /** Igual que el valor por defecto de la base, para que un usuario recién creado ya lo tenga. */
    protected $attributes = ['estado' => 'activo'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'estado' => UserStatus::class,
            'suspendido_en' => 'datetime',
        ];
    }

    /** Puede usar la app: su cuenta y su empresa están activas (stancl lee la empresa al empezar cada petición y cada job). */
    public function isActive(): bool
    {
        return $this->blockedReason() === null;
    }

    /** Por qué no puede usar la app (su cuenta o su empresa está suspendida), o null si puede. */
    public function blockedReason(): ?string
    {
        return match (true) {
            $this->estado !== UserStatus::Active => 'Tu cuenta está suspendida.',
            tenant('estado') !== TenantStatus::Active => 'Esta empresa está suspendida.',
            default => null,
        };
    }

    /**
     * Sus roles en la empresa.
     *
     * @return BelongsToMany<Role, $this>
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class)->withTimestamps();
    }

    /**
     * Los repositorios donde tiene un rol propio; el pivote dice cuál.
     *
     * @return BelongsToMany<Repository, $this>
     */
    public function repositories(): BelongsToMany
    {
        return $this->belongsToMany(Repository::class)->withPivot('role_id')->withTimestamps();
    }

    /** @return HasMany<Conversation, $this> */
    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }
}
