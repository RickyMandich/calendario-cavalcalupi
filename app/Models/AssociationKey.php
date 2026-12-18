<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Una chiave dell'associazione: ha un proprietario (membro del CD) e un possessore.
 * Il possessore è il proprietario finché non c'è una delega (holder_id o holder_name valorizzati).
 */
class AssociationKey extends Model
{
    protected $fillable = [
        'name', 'notes', 'owner_id', 'holder_id', 'holder_name',
        'delegation_reason', 'delegated_at', 'expected_return_on',
    ];

    protected function casts(): array
    {
        return [
            'delegated_at' => 'datetime',
            'expected_return_on' => 'date',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function holder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'holder_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(AssociationKeyLog::class)->latest('id');
    }

    /** Prestata a qualcun altro (utente registrato o persona esterna). */
    public function isDelegated(): bool
    {
        return $this->holder_id !== null || $this->holder_name !== null;
    }

    /** Nome di chi ha la chiave adesso. */
    public function holderLabel(): string
    {
        if ($this->holder_id !== null) {
            return $this->holder?->name ?? 'Utente eliminato';
        }

        return $this->holder_name ?? $this->ownerLabel();
    }

    public function ownerLabel(): string
    {
        return $this->owner?->name ?? 'Utente eliminato';
    }

    /** La delega ha superato la data di restituzione prevista. */
    public function isOverdue(?CarbonInterface $today = null): bool
    {
        return $this->isDelegated()
            && $this->expected_return_on !== null
            && $this->expected_return_on->lt(($today ?? now())->copy()->startOfDay());
    }

    /** True se $user ha fisicamente la chiave adesso. */
    public function isHeldBy(User $user): bool
    {
        return $this->isDelegated() ? $this->holder_id === $user->id : $this->owner_id === $user->id;
    }

    /**
     * Presta la chiave a un utente registrato ($holder) oppure a una persona esterna ($externalName).
     */
    public function delegateTo(?User $holder, ?string $externalName, string $reason, ?CarbonInterface $returnOn, ?User $actor): void
    {
        DB::transaction(function () use ($holder, $externalName, $reason, $returnOn, $actor) {
            $from = $this->holderLabel();

            $this->forceFill([
                'holder_id' => $holder?->id,
                'holder_name' => $holder ? null : $externalName,
                'delegation_reason' => $reason,
                'delegated_at' => now(),
                'expected_return_on' => $returnOn?->toDateString(),
            ])->save();

            $this->addLog('delegated', $actor, $from, $holder?->name ?? $externalName, $reason);
        });
    }

    /** La chiave torna al proprietario. */
    public function markReturned(?User $actor, ?string $note = null): void
    {
        DB::transaction(function () use ($actor, $note) {
            $from = $this->holderLabel();

            $this->forceFill([
                'holder_id' => null,
                'holder_name' => null,
                'delegation_reason' => null,
                'delegated_at' => null,
                'expected_return_on' => null,
            ])->save();

            $this->addLog('returned', $actor, $from, $this->ownerLabel(), $note);
        });
    }

    public function addLog(string $action, ?User $actor, ?string $from = null, ?string $to = null, ?string $note = null): AssociationKeyLog
    {
        return $this->logs()->create([
            'actor_id' => $actor?->id,
            'action' => $action,
            'from_label' => $from,
            'to_label' => $to,
            'note' => $note,
        ]);
    }
}
