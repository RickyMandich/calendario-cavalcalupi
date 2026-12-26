<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Spatie\Permission\Traits\HasRoles;

/**
 * REGOLA: un utente con email non verificata non può essere promosso, non può essere aggiunto a gruppi
 * e non ha il feed ICS. Fatto rispettare in Group::addUser, UserController::updateRole,
 * IcsCalendarController e app:make-admin (che verifica l'email). Ruolo e gruppi già assegnati restano
 * se la verifica riparte (cambio email) o viene annullata dallo staff.
 */
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'invited_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (User $user) {
            if (empty($user->ics_token)) {
                $user->ics_token = Str::random(64);
            }
        });
    }

    /**
     * Get ics_token, automatically generating and saving one if null.
     */
    public function getIcsTokenAttribute(?string $value): string
    {
        if (empty($value)) {
            $value = Str::random(64);
            $this->forceFill(['ics_token' => $value])->saveQuietly();
        }

        return $value;
    }

    /**
     * Groups this user belongs to.
     */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class)->withPivot('can_manage_sessions')->withTimestamps();
    }

    /**
     * Collegamento all'account Telegram (al massimo uno).
     */
    public function telegramLink(): HasOne
    {
        return $this->hasOne(TelegramLink::class);
    }

    /**
     * Events created by this user.
     */
    public function createdEvents(): HasMany
    {
        return $this->hasMany(Event::class, 'created_by');
    }

    /**
     * Mazzi di chiavi della sede di cui l'utente è proprietario (solo membri del CD).
     */
    public function ownedKeyBunches(): HasMany
    {
        return $this->hasMany(KeyBunch::class, 'owner_id');
    }

    /**
     * Mazzi di chiavi che l'utente ha in prestito (delegate a lui dal proprietario).
     */
    public function heldKeyBunches(): HasMany
    {
        return $this->hasMany(KeyBunch::class, 'holder_id');
    }

    /**
     * Segnalazioni scritte da questo utente.
     */
    public function reports(): HasMany
    {
        return $this->hasMany(Report::class);
    }

    /**
     * Event logs performed by this user.
     */
    public function eventLogs(): HasMany
    {
        return $this->hasMany(EventLog::class);
    }

    /**
     * Groups where the user can manage sessions (staff or has can_manage_sessions true).
     */
    public function managedGroups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class)
            ->wherePivot('can_manage_sessions', true)
            ->where('groups.is_active', true);
    }

    /**
     * Determine if the user can manage sessions of a given group.
     */
    public function canManageSessionsOf(Group|int $group): bool
    {
        if ($this->isStaff()) {
            return true;
        }
        $groupId = $group instanceof Group ? $group->id : $group;

        return $this->managedGroups()->where('groups.id', $groupId)->exists();
    }

    /**
     * Determine if the user is staff (ADMIN or CD).
     */
    public function isStaff(): bool
    {
        return $this->hasAnyRole(['ADMIN', 'CD']);
    }
}
