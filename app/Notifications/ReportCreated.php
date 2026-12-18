<?php

namespace App\Notifications;

use App\Models\Report;
use App\Models\TelegramLink;
use App\Services\Telegram\MessageFormatter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Inviata a CD e Admin quando qualcuno scrive una nuova segnalazione.
 */
class ReportCreated extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Report $report)
    {
    }

    /** Email, e Telegram se l'utente l'ha collegato (secondo la sua preferenza). */
    public function via(object $notifiable): array
    {
        return TelegramLink::channelsFor($notifiable);
    }

    private function authorName(): string
    {
        return $this->report->author?->name ?? 'Utente eliminato';
    }

    public function toTelegram(object $notifiable): array
    {
        $title = MessageFormatter::e($this->report->title);

        return [
            'text' => "📨 <b>Nuova segnalazione</b> ({$this->report->typeLabel()})\n<i>{$title}</i>\ndi "
                .MessageFormatter::e($this->authorName()),
            'keyboard' => MessageFormatter::keyboard([MessageFormatter::button('Apri la segnalazione', route('reports.show', $this->report))]),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Nuova segnalazione: '.$this->report->title)
            ->greeting('Ciao '.$notifiable->name.',')
            ->line("{$this->authorName()} ha scritto una nuova segnalazione ({$this->report->typeLabel()}): «{$this->report->title}».")
            ->action('Apri la segnalazione', route('reports.show', $this->report));
    }
}
