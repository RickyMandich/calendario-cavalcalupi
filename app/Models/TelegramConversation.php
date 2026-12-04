<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Stato di un flusso a passi del bot per un utente Telegram. Scade dopo pochi minuti di inattività.
 * Contiene solo id e scelte parziali: ogni azione finale ricontrolla permessi e regole del calendario.
 */
class TelegramConversation extends Model
{
    /** Minuti di inattività dopo i quali il flusso si considera abbandonato. */
    public const TTL_MINUTES = 15;

    protected $fillable = ['telegram_user_id', 'flow', 'step', 'data', 'expires_at'];

    protected function casts(): array
    {
        return [
            'telegram_user_id' => 'integer',
            'data' => 'array',
            'expires_at' => 'datetime',
        ];
    }

    /** Conversazione in corso (non scaduta) dell'utente, se c'è. */
    public static function current(int $telegramUserId): ?self
    {
        return static::where('telegram_user_id', $telegramUserId)->where('expires_at', '>', now())->first();
    }

    /** Inizia un flusso, sostituendo quello eventualmente in corso. */
    public static function begin(int $telegramUserId, string $flow, string $step, array $data = []): self
    {
        return static::updateOrCreate(
            ['telegram_user_id' => $telegramUserId],
            ['flow' => $flow, 'step' => $step, 'data' => $data, 'expires_at' => now()->addMinutes(self::TTL_MINUTES)],
        );
    }

    public static function forget(int $telegramUserId): void
    {
        static::where('telegram_user_id', $telegramUserId)->delete();
    }

    /** Passa al passo successivo aggiungendo (o sovrascrivendo) dei dati, e rinnova la scadenza. */
    public function advance(string $step, array $merge = []): void
    {
        $this->forceFill([
            'step' => $step,
            'data' => array_merge($this->data ?? [], $merge),
            'expires_at' => now()->addMinutes(self::TTL_MINUTES),
        ])->save();
    }

    public function value(string $key, mixed $default = null): mixed
    {
        return ($this->data ?? [])[$key] ?? $default;
    }
}
