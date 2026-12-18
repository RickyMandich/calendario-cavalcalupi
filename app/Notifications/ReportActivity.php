<?php

namespace App\Notifications;

use App\Models\Report;
use App\Models\TelegramLink;
use App\Services\Telegram\MessageFormatter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Novità su una segnalazione: un nuovo messaggio o un cambio di stato.
 * Va a chi deve saperlo (l'autore se risponde il CD, il CD se scrive l'autore), mai a chi ha agito.
 */
class ReportActivity extends Notification implements ShouldQueue
{
    use Queueable;

    public const COMMENT = 'comment';
    public const STATUS = 'status';

    public function __construct(
        public Report $report,
        public string $kind,
        public ?string $excerpt = null,
    ) {
    }

    /** Email, e Telegram se l'utente l'ha collegato (secondo la sua preferenza). */
    public function via(object $notifiable): array
    {
        return TelegramLink::channelsFor($notifiable);
    }

    private function headline(): string
    {
        return $this->kind === self::STATUS
            ? 'Stato aggiornato: '.$this->report->statusLabel()
            : 'Nuovo messaggio';
    }

    private function short(): ?string
    {
        return $this->excerpt ? Str::limit($this->excerpt, 300) : null;
    }

    public function toTelegram(object $notifiable): array
    {
        $title = MessageFormatter::e($this->report->title);
        $text = "📨 <b>{$this->headline()}</b>\n<i>{$title}</i>";

        if ($this->short()) {
            $text .= "\n".MessageFormatter::e($this->short());
        }

        return [
            'text' => $text,
            'keyboard' => MessageFormatter::keyboard([MessageFormatter::button('Apri la segnalazione', route('reports.show', $this->report))]),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject($this->headline().': '.$this->report->title)
            ->greeting('Ciao '.$notifiable->name.',')
            ->line("Novità sulla segnalazione «{$this->report->title}»: {$this->headline()}.");

        if ($this->short()) {
            $mail->line($this->short());
        }

        return $mail->action('Apri la segnalazione', route('reports.show', $this->report));
    }
}
