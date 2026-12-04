<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Token di collegamento Telegram: monouso, scade in pochi minuti, salvato solo come hash.
 */
class TelegramLinkToken extends Model
{
    /** Validità del token in minuti. */
    public const TTL_MINUTES = 10;

    protected $fillable = [
        'token_hash',
        'user_id',
        'telegram_user_id',
        'telegram_username',
        'expires_at',
        'used_at',
    ];

    protected function casts(): array
    {
        return [
            'telegram_user_id' => 'integer',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    public static function hash(string $raw): string
    {
        return hash('sha256', $raw);
    }

    /** Token ancora utilizzabile: non usato e non scaduto. */
    public function scopeUsable(Builder $query): Builder
    {
        return $query->whereNull('used_at')->where('expires_at', '>', now());
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Nato dal sito (Profilo → Collega Telegram): lo completa il bot. */
    public function isFromSite(): bool
    {
        return $this->user_id !== null;
    }

    public function markUsed(): void
    {
        $this->forceFill(['used_at' => now()])->save();
    }
}
