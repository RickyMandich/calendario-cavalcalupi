<?php

namespace App\Telegram\Flows;

use App\Exceptions\SchedulingException;
use App\Models\SessionSwapRequest;
use App\Services\SessionSwapService;
use App\Services\Telegram\MessageFormatter;
use App\Telegram\Context;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * /richieste: elenco delle richieste di cambio giorno in attesa (visibile a ogni utente collegato), con i pulsanti
 * per annullarne una (con conferma) e per offrire uno scambio. Non ha passi: non usa conversazioni.
 */
class RequestsCommand extends Flow
{
    private const MAX_SHOWN = 10;

    public static function code(): string
    {
        return 'r';
    }

    public function handle(Context $ctx, string $args = ''): void
    {
        $this->render($ctx);
    }

    /** Nella lista «x» non interrompe nulla: torna all'elenco. */
    public function callback(Context $ctx, string $action, ?string $arg): void
    {
        if ($action === 'x') {
            $this->render($ctx);

            return;
        }

        $this->onCallback($ctx, $action, $arg);
    }

    protected function onCallback(Context $ctx, string $action, ?string $arg): void
    {
        match ($action) {
            'c' => $this->confirmCancel($ctx, (int) $arg),
            'cy' => $this->cancel($ctx, (int) $arg),
            'o' => app(OfferSwapFlow::class)->start($ctx, (int) $arg),
            default => $ctx->answer(),
        };
    }

    private function render(Context $ctx): void
    {
        $service = app(SessionSwapService::class);
        $groupIds = $this->manageableGroups($ctx->user)->pluck('id');

        $all = SessionSwapRequest::pending()
            ->with(['event.group', 'group', 'requester'])
            ->orderBy('target_date')
            ->orderBy('id')
            ->get()
            ->filter(fn (SessionSwapRequest $r) => $r->event);

        if ($all->isEmpty()) {
            $this->show($ctx, 'Nessuna richiesta di cambio giorno in attesa.');

            return;
        }

        $shown = $all->take(self::MAX_SHOWN)->values();

        $lines = ['<b>Richieste di cambio giorno in attesa</b>'];
        $rows = [];

        foreach ($shown as $i => $r) {
            $n = $i + 1;
            $lines[] = '';
            $lines[] = "{$n}. <i>".MessageFormatter::e(MessageFormatter::label($r->event)).'</i>: da '
                .MessageFormatter::day($r->from_date).' a '.MessageFormatter::day($r->target_date)
                .($r->requester ? ' (richiesta di '.MessageFormatter::e($r->requester->name).')' : '');

            if ($service->canCancel($r, $ctx->user)) {
                $rows[] = [$this->button("❌ Annulla n. {$n}", 'c', $r->id)];
            }
            if ($groupIds->contains(fn ($id) => $id !== $r->group_id)) {
                $rows[] = [$this->button("🔁 Offri scambio per n. {$n}", 'o', $r->id)];
            }
        }

        if ($all->count() > self::MAX_SHOWN) {
            $lines[] = '';
            $lines[] = '…e altre '.($all->count() - self::MAX_SHOWN).': le trovi sul sito.';
        }

        $this->show($ctx, implode("\n", $lines), $rows);
    }

    private function confirmCancel(Context $ctx, int $id): void
    {
        $request = SessionSwapRequest::pending()->with(['event.group'])->find($id);
        if (! $request || ! $request->event) {
            $this->show($ctx, 'Questa richiesta non è più in attesa.');

            return;
        }

        if (! app(SessionSwapService::class)->canCancel($request, $ctx->user)) {
            $this->alert($ctx, 'Non puoi annullare questa richiesta.');

            return;
        }

        $this->show(
            $ctx,
            'Annullare la richiesta per <i>'.MessageFormatter::e(MessageFormatter::label($request->event)).'</i> (da '
            .MessageFormatter::day($request->from_date).' a '.MessageFormatter::day($request->target_date).')?',
            [
                [$this->button('Sì, annulla la richiesta', 'cy', $request->id)],
                [$this->button('No, torna all\'elenco', 'x')],
            ]
        );
    }

    private function cancel(Context $ctx, int $id): void
    {
        $request = SessionSwapRequest::find($id);
        if (! $request) {
            $this->show($ctx, 'Questa richiesta non esiste più.');

            return;
        }

        try {
            app(SessionSwapService::class)->cancel($request, $ctx->user);
        } catch (AuthorizationException) {
            $this->alert($ctx, 'Non puoi annullare questa richiesta.');

            return;
        } catch (SchedulingException $e) {
            $this->show($ctx, '⚠️ '.MessageFormatter::e($e->getMessage()));

            return;
        }

        $this->show($ctx, '✅ Richiesta annullata.');
    }
}
