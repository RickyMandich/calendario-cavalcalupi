<?php

namespace App\Telegram\Flows;

use App\Exceptions\SchedulingException;
use App\Models\Event;
use App\Models\TelegramConversation;
use App\Services\SessionSwapService;
use App\Services\Telegram\MessageFormatter;
use App\Telegram\Context;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * /sposta: richiesta di cambio giorno di una sessione (orario invariato). Passi: sessione → giorno → conferma.
 * Si propongono anche i giorni pieni: la richiesta resta in attesa di uno scambio o di un posto libero.
 * Le regole le applica SessionSwapService, le stesse del pulsante «Richiedi cambio giorno» del sito.
 */
class MoveSessionFlow extends Flow
{
    public static function code(): string
    {
        return 's';
    }

    public function handle(Context $ctx, string $args = ''): void
    {
        $this->begin($ctx, 'pick');

        $this->showSessionPicker($ctx, 'Quale sessione vuoi spostare di giorno?');
    }

    protected function onCallback(Context $ctx, string $action, ?string $arg): void
    {
        $conversation = $this->requireConversation($ctx);
        if (! $conversation) {
            return;
        }

        match ($action) {
            'sp' => $this->expect($ctx, $conversation, 'pick') ? $this->showSessionPicker($ctx, 'Quale sessione vuoi spostare di giorno?', (int) $arg) : null,
            'e' => $this->pickSession($ctx, $conversation, (int) $arg),
            'dp' => $this->expect($ctx, $conversation, 'day') ? $this->showDays($ctx, $conversation, (int) $arg) : null,
            'd' => $this->pickDay($ctx, $conversation, $arg),
            'ok' => $this->send($ctx, $conversation),
            default => $ctx->answer(),
        };
    }

    private function pickSession(Context $ctx, TelegramConversation $conversation, int $eventId): void
    {
        if (! $this->expect($ctx, $conversation, 'pick')) {
            return;
        }

        $event = $this->findManageableSession($ctx, $eventId);
        if (! $event) {
            $this->alert($ctx, 'Non puoi spostare questa sessione.');

            return;
        }

        $conversation->advance('day', [
            'event_id' => $event->id,
            'day_mode' => 'usable',
            'day_exclude' => $event->start_time->toDateString(),
        ]);

        $this->showDays($ctx, $conversation, 0);
    }

    private function showDays(Context $ctx, TelegramConversation $conversation, int $page): void
    {
        $event = Event::with('group')->find((int) $conversation->value('event_id'));
        if (! $event) {
            $this->done($ctx, 'La sessione non esiste più.');

            return;
        }

        $this->showDayPicker(
            $ctx,
            $conversation,
            'A quale giorno vuoi spostare <i>'.MessageFormatter::e(MessageFormatter::label($event)).'</i> ('.MessageFormatter::day($event->start_time).')?'."\n"
            .'Se il giorno è pieno la richiesta resta in attesa: si esegue appena si libera un posto o se un altro gruppo propone uno scambio.',
            $page
        );
    }

    private function pickDay(Context $ctx, TelegramConversation $conversation, ?string $value): void
    {
        if (! $this->expect($ctx, $conversation, 'day')) {
            return;
        }

        $date = $this->validDate($value);
        $event = Event::with('group')->find((int) $conversation->value('event_id'));
        if (! $date || ! $event) {
            $this->alert($ctx, 'Giorno non valido.');

            return;
        }

        $conversation->advance('confirm', ['date' => $date->toDateString()]);

        $text = '<b>Cambio giorno</b>'
            ."\nSessione: ".MessageFormatter::e(MessageFormatter::label($event))
            ."\nDa: ".MessageFormatter::day($event->start_time)
            ."\nA: ".MessageFormatter::day($date)
            ."\nOrario: invariato (".MessageFormatter::time($event->start_time, $event->end_time).')'
            ."\n\nConfermi?";

        $this->show($ctx, $text, [[$this->button('✅ Conferma', 'ok')], [$this->cancelButton()]]);
    }

    private function send(Context $ctx, TelegramConversation $conversation): void
    {
        if (! $this->expect($ctx, $conversation, 'confirm')) {
            return;
        }

        $event = $this->findManageableSession($ctx, (int) $conversation->value('event_id'));
        $date = $this->validDate($conversation->value('date'));
        if (! $event || ! $date) {
            $this->done($ctx, 'Non è più possibile spostare questa sessione.');

            return;
        }

        try {
            $result = app(SessionSwapService::class)->request($event, $date, $ctx->user);
        } catch (SchedulingException|AuthorizationException $e) {
            $this->failure($ctx, $e);

            return;
        }

        $this->done($ctx, $this->outcome($result));
    }
}
