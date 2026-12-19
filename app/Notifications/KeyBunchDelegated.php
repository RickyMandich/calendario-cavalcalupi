<?php

namespace App\Notifications;

use App\Models\KeyBunch;
use App\Models\TelegramLink;
use App\Services\Telegram\MessageFormatter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Inviata a chi riceve in prestito un mazzo di chiavi della sede (solo utenti registrati).
 */
class KeyBunchDelegated extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public KeyBunch $bunch)
    {
    }

    /** Email, e Telegram se l'utente l'ha collegato (secondo la sua preferenza). */
    public function via(object $notifiable): array
    {
        return TelegramLink::channelsFor($notifiable);
    }

    private function details(): string
    {
        $text = "Proprietario: {$this->bunch->ownerLabel()}. Motivo: {$this->bunch->delegation_reason}.";

        if ($this->bunch->expected_return_on) {
            $text .= ' Da restituire entro il '.$this->bunch->expected_return_on->format('d/m/Y').'.';
        }

        return $text;
    }

    public function toTelegram(object $notifiable): array
    {
        return [
            'text' => '🔑 <b>Ti è stato affidato un mazzo di chiavi</b>'
                ."\n<i>".MessageFormatter::e($this->bunch->name).'</i>'
                ."\n".MessageFormatter::e($this->details()),
            'keyboard' => MessageFormatter::keyboard([MessageFormatter::button('Apri i mazzi di chiavi', route('key-bunches.index'))]),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Ti è stato affidato un mazzo di chiavi della sede')
            ->greeting('Ciao '.$notifiable->name.',')
            ->line("Ti è stato affidato il {$this->bunch->name} (mazzo di chiavi della sede). {$this->details()}")
            ->action('Apri i mazzi di chiavi', route('key-bunches.index'));
    }
}
