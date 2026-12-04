<?php

namespace App\Telegram\Flows;

use App\Exceptions\SchedulingException;
use App\Models\Event;
use App\Models\SessionSwapRequest;
use App\Models\TelegramConversation;
use App\Models\User;
use App\Services\SessionSwapService;
use App\Services\Telegram\MessageFormatter;
use App\Telegram\Context;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * «Offri scambio»: dato un cambio giorno in attesa (giorno pieno), un altro gruppo offre una sua sessione del giorno
 * richiesto. Il bot invia la richiesta «a specchio» e SessionSwapService, trovandola, esegue lo scambio in un'unica
 * transazione (orario e durata di ciascuna sessione restano invariati). Si entra dal pulsante sotto il messaggio nel
 * gruppo (`/start swap_<id>`) o da /richieste. Passi: sessione da offrire → conferma.
 */
class OfferSwapFlow extends Flow
{
    public static function code(): string
    {
        return 'o';
    }

    public function handle(Context $ctx, string $args = ''): void
    {
        $ctx->reply('Per offrire uno scambio usa il pulsante «Offri scambio» sotto la richiesta, nel gruppo o in /richieste.');
    }

    public function start(Context $ctx, int $requestId): void
    {
        $request = $this->pendingRequest($requestId);
        if (! $request) {
            $this->done($ctx, 'Questa richiesta non è più in attesa.');

            return;
        }

        $candidates = $this->candidates($ctx->user, $request);
        $from = MessageFormatter::day($request->from_date);
        $target = MessageFormatter::day($request->target_date);
        $who = MessageFormatter::e($request->group?->name ?? 'Un gruppo');

        if ($candidates->isEmpty()) {
            $this->done($ctx, "Il gruppo <i>{$who}</i> vorrebbe passare a <b>{$target}</b>. Per offrire uno scambio devi gestire una sessione di un altro gruppo in quel giorno: non ne ho trovate.");

            return;
        }

        $this->begin($ctx, 'pick', ['request_id' => $request->id]);

        $rows = $candidates->map(fn (Event $e) => [
            $this->button(mb_strimwidth($this->shortDay($e->start_time).' · '.MessageFormatter::label($e), 0, 58, '…'), 'e', $e->id),
        ])->values()->all();
        $rows[] = [$this->cancelButton()];

        $this->show(
            $ctx,
            "Il gruppo <i>{$who}</i> vorrebbe spostare «".MessageFormatter::e(MessageFormatter::label($request->event))."» da {$from} a {$target}, ma {$target} è pieno.\n"
            ."Se offri una tua sessione di {$target}, le due sessioni si scambiano il giorno (orari invariati).\n\nQuale offri?",
            $rows
        );
    }

    protected function onCallback(Context $ctx, string $action, ?string $arg): void
    {
        $conversation = $this->requireConversation($ctx);
        if (! $conversation) {
            return;
        }

        match ($action) {
            'e' => $this->pickSession($ctx, $conversation, (int) $arg),
            'ok' => $this->offer($ctx, $conversation),
            default => $ctx->answer(),
        };
    }

    private function pickSession(Context $ctx, TelegramConversation $conversation, int $eventId): void
    {
        if (! $this->expect($ctx, $conversation, 'pick')) {
            return;
        }

        $request = $this->pendingRequest((int) $conversation->value('request_id'));
        if (! $request) {
            $this->done($ctx, 'Questa richiesta non è più in attesa.');

            return;
        }

        $event = $this->candidates($ctx->user, $request)->firstWhere('id', $eventId);
        if (! $event) {
            $this->alert($ctx, 'Non puoi offrire questa sessione.');

            return;
        }

        $conversation->advance('confirm', ['event_id' => $event->id]);

        $text = '<b>Scambio di giorno</b>'
            ."\n".MessageFormatter::e(MessageFormatter::label($event)).': da '.MessageFormatter::day($event->start_time).' a '.MessageFormatter::day($request->from_date)
            ."\n".MessageFormatter::e(MessageFormatter::label($request->event)).': da '.MessageFormatter::day($request->event->start_time).' a '.MessageFormatter::day($request->target_date)
            ."\nOrari invariati.\n\nConfermi?";

        $this->show($ctx, $text, [[$this->button('✅ Conferma lo scambio', 'ok')], [$this->cancelButton()]]);
    }

    private function offer(Context $ctx, TelegramConversation $conversation): void
    {
        if (! $this->expect($ctx, $conversation, 'confirm')) {
            return;
        }

        $request = $this->pendingRequest((int) $conversation->value('request_id'));
        $event = $request ? $this->candidates($ctx->user, $request)->firstWhere('id', (int) $conversation->value('event_id')) : null;
        if (! $request || ! $event) {
            $this->done($ctx, 'Non è più possibile offrire questo scambio: la richiesta o la sessione sono cambiate.');

            return;
        }

        try {
            $result = app(SessionSwapService::class)->request($event, $request->from_date, $ctx->user);
        } catch (SchedulingException|AuthorizationException $e) {
            $this->failure($ctx, $e);

            return;
        }

        $this->done($ctx, $this->outcome($result));
    }

    private function pendingRequest(int $id): ?SessionSwapRequest
    {
        $request = SessionSwapRequest::pending()->with(['event.group', 'group'])->find($id);

        return $request && $request->event ? $request : null;
    }

    /**
     * Sessioni che l'utente può offrire: nel giorno richiesto, di un altro gruppo attivo, che può gestire
     * e senza altre richieste in corso.
     *
     * @return Collection<int, Event>
     */
    private function candidates(User $user, SessionSwapRequest $request): Collection
    {
        return Event::with('group')
            ->where('type', 'session')
            ->whereDate('start_time', $request->target_date->toDateString())
            ->where('start_time', '>=', now())
            ->where('group_id', '!=', $request->group_id)
            ->whereHas('group', fn ($g) => $g->where('is_active', true))
            ->orderBy('start_time')
            ->get()
            ->filter(fn (Event $e) => Gate::forUser($user)->allows('update-session', $e)
                && ! SessionSwapRequest::pending()->where('event_id', $e->id)->exists())
            ->values();
    }
}
