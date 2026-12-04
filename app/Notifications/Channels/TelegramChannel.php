<?php

namespace App\Notifications\Channels;

use App\Services\Telegram\TelegramNotifier;
use Illuminate\Notifications\Notification;

/**
 * Canale «Telegram» delle notifiche Laravel: scrive in privato all'account collegato.
 * La notifica deve avere `toTelegram($notifiable): array` con ['text' => HTML, 'keyboard' => ?array, 'silent' => bool].
 * L'invio passa da TelegramNotifier (in coda, mai bloccante per il sito).
 */
class TelegramChannel
{
    public function __construct(private TelegramNotifier $notifier)
    {
    }

    public function send(object $notifiable, Notification $notification): void
    {
        $link = $notifiable->telegramLink ?? null;

        if (! $link || ! method_exists($notification, 'toTelegram')) {
            return;
        }

        $this->notifier->sendPrivate($link->telegram_user_id, $notification->toTelegram($notifiable));
    }
}
