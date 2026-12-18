<?php

namespace App\Notifications;

use App\Models\AssociationKey;
use App\Models\TelegramLink;
use App\Services\Telegram\MessageFormatter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Inviata a chi riceve in prestito una chiave dell'associazione (solo utenti registrati).
 */
class KeyDelegated extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public AssociationKey $key)
    {
    }

    /** Email, e Telegram se l'utente l'ha collegato (secondo la sua preferenza). */
    public function via(object $notifiable): array
    {
        return TelegramLink::channelsFor($notifiable);
    }

    private function details(): string
    {
        $text = "Proprietario: {$this->key->ownerLabel()}. Motivo: {$this->key->delegation_reason}.";

        if ($this->key->expected_return_on) {
            $text .= ' Da restituire entro il '.$this->key->expected_return_on->format('d/m/Y').'.';
        }

        return $text;
    }

    public function toTelegram(object $notifiable): array
    {
        return [
            'text' => '🔑 <b>Ti è stata affidata una chiave</b>'
                ."\n<i>".MessageFormatter::e($this->key->name).'</i>'
                ."\n".MessageFormatter::e($this->details()),
            'keyboard' => MessageFormatter::keyboard([MessageFormatter::button('Apri le chiavi', route('keys.index'))]),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Ti è stata affidata una chiave dell\'associazione')
            ->greeting('Ciao '.$notifiable->name.',')
            ->line("Ti è stata affidata la chiave «{$this->key->name}» dell'associazione. {$this->details()}")
            ->action('Apri le chiavi', route('keys.index'));
    }
}
