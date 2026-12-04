<?php

namespace App\Models;

use App\Notifications\Channels\TelegramChannel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Collegamento permanente account del sito <-> account Telegram.
 * I permessi sono sempre quelli attuali dell'utente del sito: qui non si copia nessun ruolo.
 */
class TelegramLink extends Model
{
    /** Dove ricevere le notifiche personali: valore => etichetta. */
    public const CHANNELS = [
        'mail' => 'Solo email',
        'telegram' => 'Solo Telegram',
        'both' => 'Email e Telegram',
    ];

    protected $fillable = [
        'user_id',
        'telegram_user_id',
        'telegram_username',
        'notification_channel',
    ];

    protected function casts(): array
    {
        return [
            'telegram_user_id' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** "@nome" se l'utente Telegram ha uno username, altrimenti l'id numerico. */
    public function displayName(): string
    {
        return $this->telegram_username ? '@'.$this->telegram_username : (string) $this->telegram_user_id;
    }

    /**
     * Canali delle notifiche personali (cambio giorno eseguito, scambio confermato) per $notifiable,
     * secondo la sua preferenza. Senza Telegram collegato, o con il bot spento, resta l'email di sempre.
     *
     * @return list<string>
     */
    public static function channelsFor(object $notifiable): array
    {
        $link = $notifiable->telegramLink ?? null;

        if (! $link || blank(config('services.telegram.token'))) {
            return ['mail'];
        }

        return match ($link->notification_channel) {
            'mail' => ['mail'],
            'telegram' => [TelegramChannel::class],
            default => ['mail', TelegramChannel::class],
        };
    }
}
