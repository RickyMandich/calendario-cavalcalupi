<?php

namespace App\Notifications;

use App\Models\Event;
use App\Models\TelegramLink;
use App\Services\Telegram\MessageFormatter;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SessionSwapped extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Event $event,
        public CarbonInterface $oldStart,
        public CarbonInterface $newStart,
        public ?string $otherTitle,
        public ?string $otherGroup,
    ) {
    }

    /** Email, e Telegram se l'utente l'ha collegato (secondo la sua preferenza). */
    public function via(object $notifiable): array
    {
        return TelegramLink::channelsFor($notifiable);
    }

    public function toTelegram(object $notifiable): array
    {
        $label = MessageFormatter::e(MessageFormatter::label($this->event));

        return [
            'text' => "🤝 <b>Scambio confermato</b>\n<i>{$label}</i> passa da "
                .MessageFormatter::day($this->oldStart).' a '.MessageFormatter::day($this->newStart).'.'
                ."\nScambio concordato con «".MessageFormatter::e($this->otherTitle ?? '-').'» del gruppo '.MessageFormatter::e($this->otherGroup ?? '-').'.',
            'keyboard' => MessageFormatter::keyboard([MessageFormatter::button('Apri la sessione', route('events.show', $this->event))]),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $groupName = $this->event->group?->name ?? 'il tuo gruppo';

        return (new MailMessage)
            ->subject('Scambio sessione confermato')
            ->greeting('Ciao '.$notifiable->name.',')
            ->line("La sessione «{$this->event->title}» del gruppo {$groupName} passa da {$this->oldStart->format('d/m/Y H:i')} a {$this->newStart->format('d/m/Y H:i')}.")
            ->line('Scambio concordato con la sessione «'.($this->otherTitle ?? '-').'» del gruppo '.($this->otherGroup ?? '-').'.')
            ->action('Apri la sessione', route('events.show', $this->event));
    }
}
