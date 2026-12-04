<?php

namespace App\Telegram\Flows;

use App\Actions\CancelEvent;
use App\Models\TelegramConversation;
use App\Services\Telegram\MessageFormatter;
use App\Telegram\Context;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * /annulla: annulla una sessione (con conferma). Il posto si libera: chi era in attesa di quel giorno può passare,
 * e il gruppo Telegram riceve l'avviso dall'osservatore degli eventi.
 * Il CD e l'Admin vedono anche assemblee ed eventi associativi e le sessioni di ogni gruppo.
 */
class CancelSessionFlow extends Flow
{
    public static function code(): string
    {
        return 'a';
    }

    public function handle(Context $ctx, string $args = ''): void
    {
        $this->begin($ctx, 'pick');

        $this->showSessionPicker($ctx, $this->header($ctx), 0, true);
    }

    protected function onCallback(Context $ctx, string $action, ?string $arg): void
    {
        $conversation = $this->requireConversation($ctx);
        if (! $conversation) {
            return;
        }

        match ($action) {
            'sp' => $this->expect($ctx, $conversation, 'pick') ? $this->showSessionPicker($ctx, $this->header($ctx), (int) $arg, true) : null,
            'e' => $this->pickEvent($ctx, $conversation, (int) $arg),
            'ok' => $this->cancel($ctx, $conversation),
            default => $ctx->answer(),
        };
    }

    private function header(Context $ctx): string
    {
        return $ctx->user->isStaff()
            ? 'Quale sessione, assemblea o evento vuoi annullare?'
            : 'Quale sessione vuoi annullare?';
    }

    private function pickEvent(Context $ctx, TelegramConversation $conversation, int $eventId): void
    {
        if (! $this->expect($ctx, $conversation, 'pick')) {
            return;
        }

        $event = $this->findManageableEvent($ctx, $eventId);
        if (! $event) {
            $this->alert($ctx, 'Non puoi annullare questo evento.');

            return;
        }

        $conversation->advance('confirm', ['event_id' => $event->id]);

        $text = ($event->type === 'session' ? '<b>Annullare la sessione?</b>' : '<b>Annullare l\'evento?</b>')
            ."\n".MessageFormatter::e(MessageFormatter::label($event))
            ."\n".MessageFormatter::day($event->start_time).', '.MessageFormatter::time($event->start_time, $event->end_time)
            ."\n\n".($event->type === 'session'
                ? 'Il posto si libera e il gruppo Telegram viene avvisato.'
                : 'Il gruppo Telegram viene avvisato.');

        $this->show($ctx, $text, [
            [$this->button($event->type === 'session' ? '🗑 Sì, annulla la sessione' : '🗑 Sì, annulla l\'evento', 'ok')],
            [$this->cancelButton('No, lascialo')],
        ]);
    }

    private function cancel(Context $ctx, TelegramConversation $conversation): void
    {
        if (! $this->expect($ctx, $conversation, 'confirm')) {
            return;
        }

        $event = $this->findManageableEvent($ctx, (int) $conversation->value('event_id'));
        if (! $event) {
            $this->done($ctx, 'L\'evento non esiste più o non puoi annullarlo.');

            return;
        }

        $label = MessageFormatter::label($event);
        $day = MessageFormatter::day($event->start_time);

        try {
            $wasSession = app(CancelEvent::class)->handle($event, $ctx->user);
        } catch (AuthorizationException $e) {
            $this->failure($ctx, $e);

            return;
        }

        $this->done($ctx, ($wasSession ? '✅ Sessione annullata: ' : '✅ Evento annullato: ').'<i>'.MessageFormatter::e($label)."</i>, {$day}.");
    }
}
