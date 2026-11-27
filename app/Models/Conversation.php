<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Observers\ConversationObserver;
use Database\Factories\ConversationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una conversación con el agente: la unidad que persiste entre turnos. Pertenece a un tenant (lo pone
 * el contexto) y a un usuario de ese tenant (la base lo exige); ninguno de los dos es asignable.
 */
#[Fillable(['titulo'])]
#[ObservedBy(ConversationObserver::class)]
class Conversation extends Model
{
    /** @use HasFactory<ConversationFactory> */
    use BelongsToTenant, HasFactory, HasUlids;

    protected $table = 'conversaciones';

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function belongsToUser(User $user): bool
    {
        return $this->user_id === $user->id;
    }
}
