<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * Invito a chi ha ricevuto un account creato dallo staff: link firmato per scegliere la password.
 * Il token è del broker `invites` (config/auth.php).
 */
class AccountInvitation extends Notification
{
    public const DAYS = 7;

    public function __construct(public string $token)
    {
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = URL::temporarySignedRoute('invite.show', now()->addDays(self::DAYS), [
            'token' => $this->token,
            'email' => $notifiable->email,
        ]);

        return (new MailMessage)
            ->subject('Il tuo account Cavalcalupi')
            ->greeting('Ciao '.$notifiable->name.',')
            ->line('È stato creato per te un account sul calendario dell\'associazione.')
            ->action('Scegli la password', $url)
            ->line('Il link vale '.self::DAYS.' giorni. Se non te lo aspettavi, ignora questo messaggio.');
    }
}
