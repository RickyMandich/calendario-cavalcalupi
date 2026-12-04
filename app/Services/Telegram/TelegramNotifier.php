<?php

namespace App\Services\Telegram;

use App\Jobs\SendTelegramMessage;
use App\Models\Event;
use App\Models\TelegramLink;
use App\Models\TelegramSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Punto unico da cui il sito manda messaggi a Telegram. Non invia mai in modo sincrono: mette in coda un job
 * DOPO il commit della transazione corrente (se la transazione viene annullata non parte nulla), così Telegram
 * non può né rallentare né rompere le operazioni del sito.
 *
 * Un messaggio è un array ['text' => string, 'keyboard' => ?array, 'silent' => bool] (vedi MessageFormatter).
 */
class TelegramNotifier
{
    private static int $muted = 0;

    /**
     * Esegue $callback senza che gli osservatori mandino messaggi (es. import: un solo riepilogo alla fine).
     */
    public static function muted(callable $callback): mixed
    {
        self::$muted++;
        try {
            return $callback();
        } finally {
            self::$muted--;
        }
    }

    public static function isMuted(): bool
    {
        return self::$muted > 0;
    }

    /** Senza token il bot e le notifiche sono spenti. */
    public function enabled(): bool
    {
        return filled(config('services.telegram.token'));
    }

    /**
     * Gruppo e topic delle notifiche, se impostati con /imposta_topic.
     *
     * @return array{chat_id: string, thread_id: ?int}|null
     */
    public function target(): ?array
    {
        $chat = TelegramSetting::get(TelegramSetting::GROUP_CHAT);
        if (blank($chat)) {
            return null;
        }

        $topic = TelegramSetting::get(TelegramSetting::TOPIC);

        return ['chat_id' => $chat, 'thread_id' => filled($topic) ? (int) $topic : null];
    }

    public function forgetTarget(): void
    {
        TelegramSetting::forget(TelegramSetting::GROUP_CHAT);
        TelegramSetting::forget(TelegramSetting::TOPIC);
    }

    /** Notifica nel topic del gruppo. */
    public function send(array $message): void
    {
        if (! $this->enabled() || self::isMuted()) {
            return;
        }

        if (! $this->target()) {
            $this->warnTopicMissing();

            return;
        }

        DB::afterCommit(fn () => SendTelegramMessage::dispatch(
            $message['text'],
            $message['keyboard'] ?? null,
            (bool) ($message['silent'] ?? false),
        ));
    }

    /** Messaggio in chat privata (l'id della chat coincide con l'id utente Telegram). */
    public function sendPrivate(int $telegramUserId, array $message): void
    {
        if (! $this->enabled()) {
            return;
        }

        DB::afterCommit(fn () => SendTelegramMessage::dispatch(
            $message['text'],
            $message['keyboard'] ?? null,
            (bool) ($message['silent'] ?? false),
            $telegramUserId,
        ));
    }

    /**
     * Il topic non è impostato (o è stato cancellato): le notifiche non partono e i CD/Admin collegati
     * ricevono un avviso in privato (al massimo uno ogni 6 ore).
     */
    public function warnTopicMissing(): void
    {
        if (! $this->enabled() || ! Cache::add('telegram:topic-warning', 1, now()->addHours(6))) {
            return;
        }

        $text = '⚠️ <b>Notifiche Telegram ferme</b>'
            ."\nIl topic del gruppo non è impostato (o non esiste più), quindi le comunicazioni sul calendario non arrivano nel gruppo."
            ."\nPer ripristinarle scrivi /imposta_topic dentro il topic «presenza» del gruppo.";

        TelegramLink::with('user')->get()
            ->filter(fn (TelegramLink $link) => $link->user?->isStaff())
            ->each(fn (TelegramLink $link) => $this->sendPrivate($link->telegram_user_id, ['text' => $text]));
    }

    /**
     * Un solo messaggio riepilogativo per un'importazione (le notifiche delle singole righe sono silenziate).
     *
     * @param  iterable<Event>  $events
     */
    public function importSummary(iterable $events): void
    {
        $events = collect($events);
        if ($events->isEmpty()) {
            return;
        }

        $sessions = $events->where('type', 'session')->count();

        $this->send(MessageFormatter::importSummary(
            $sessions,
            $events->count() - $sessions,
            $events->min('start_time'),
            $events->max('start_time'),
        ));
    }
}
