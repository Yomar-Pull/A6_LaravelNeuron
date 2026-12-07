<?php

namespace App\Models;

use App\Observers\ConversationObserver;
use Database\Factories\ConversationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Una conversación con el agente: la unidad que persiste entre turnos. Es de un
 * usuario, que no es asignable en masa.
 */
#[Fillable(['titulo'])]
#[ObservedBy(ConversationObserver::class)]
class Conversation extends Model
{
    /** @use HasFactory<ConversationFactory> */
    use HasFactory, HasUlids;

    protected $table = 'conversaciones';

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<PlanProposal, $this> */
    public function planProposals(): HasMany
    {
        return $this->hasMany(PlanProposal::class, 'conversacion_id');
    }

    /** @return HasMany<ExecutionPlan, $this> */
    public function executionPlans(): HasMany
    {
        return $this->hasMany(ExecutionPlan::class, 'conversacion_id');
    }
}
