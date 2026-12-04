<?php

namespace App\Telegram\Flows;

use App\Exceptions\SchedulingException;
use App\Models\Event;
use App\Models\Group;
use App\Models\TelegramConversation;
use App\Models\User;
use App\Services\CalendarScheduler;
use App\Services\Telegram\MessageFormatter;
use App\Telegram\Context;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Base dei comandi a passi in chat privata (/nuova, /sposta, /annulla, /modifica, offerta di scambio, /richieste).
 *
 * - callback_data = «{codice}:{azione}[:{argomento}]» (max 64 byte), instradato da BotHandler;
 * - le scelte parziali stanno in TelegramConversation (una per utente, scade dopo 15 minuti);
 * - ogni azione che scrive passa da App\Actions\* o SessionSwapService, che ricontrollano permessi e regole del
 *   calendario per l'utente collegato: i flussi propongono solo ciò che l'utente può fare, ma non sono loro a decidere;
 * - le risposte ai pulsanti modificano il messaggio in cui si trovano, quelle al testo scritto sono messaggi nuovi.
 */
abstract class Flow
{
    protected const PER_PAGE = 8;

    /** Codice di una lettera usato nei callback_data. */
    abstract public static function code(): string;

    /** Ingresso dal comando in chat. */
    abstract public function handle(Context $ctx, string $args = ''): void;

    abstract protected function onCallback(Context $ctx, string $action, ?string $arg): void;

    /** Testo libero scritto durante il flusso (es. titolo, orario). */
    public function text(Context $ctx, TelegramConversation $conversation): void
    {
        $ctx->reply('Usa i pulsanti del messaggio precedente (✖ Annulla per interrompere).');
    }

    /** Pressione di un pulsante. «x» interrompe sempre il flusso. */
    public function callback(Context $ctx, string $action, ?string $arg): void
    {
        if ($action === 'x') {
            $this->done($ctx, 'Operazione annullata.');

            return;
        }

        $this->onCallback($ctx, $action, $arg);
    }

    // ---------------------------------------------------------------------------------------------
    // Conversazione e messaggi
    // ---------------------------------------------------------------------------------------------

    protected function begin(Context $ctx, string $step, array $data = []): TelegramConversation
    {
        return TelegramConversation::begin($ctx->fromId, static::code(), $step, $data);
    }

    protected function requireConversation(Context $ctx): ?TelegramConversation
    {
        $conversation = TelegramConversation::current($ctx->fromId);
        if ($conversation && $conversation->flow === static::code()) {
            return $conversation;
        }

        $ctx->answer('Questa operazione è scaduta: ricomincia dal comando.', true);

        return null;
    }

    /** Il pulsante premuto deve appartenere al passo in corso (evita di rieseguire vecchi messaggi). */
    protected function expect(Context $ctx, TelegramConversation $conversation, string $step): bool
    {
        if ($conversation->step === $step) {
            return true;
        }

        $ctx->answer('Questo passaggio non è più valido.', true);

        return false;
    }

    protected function alert(Context $ctx, string $message): void
    {
        $ctx->answer($message, true);
    }

    /** Mostra un passo: modifica il messaggio del pulsante premuto oppure ne invia uno nuovo. */
    protected function show(Context $ctx, string $text, array $rows = []): void
    {
        $markup = $rows ? ['inline_keyboard' => $rows] : null;

        if ($ctx->kind === 'callback') {
            $ctx->answer();
            $ctx->edit($text, $markup);

            return;
        }

        $ctx->reply($text, $markup ? ['reply_markup' => $markup] : []);
    }

    /** Fine del flusso: toglie lo stato e mostra il messaggio finale (senza pulsanti). */
    protected function done(Context $ctx, string $text): void
    {
        TelegramConversation::forget($ctx->fromId);
        $this->show($ctx, $text);
    }

    /** Errore di regola o di permesso al momento di scrivere: si chiude il flusso spiegando il motivo. */
    protected function failure(Context $ctx, SchedulingException|AuthorizationException $e): void
    {
        $this->done($ctx, $e instanceof SchedulingException
            ? '⚠️ '.MessageFormatter::e($e->getMessage())
            : 'Non hai il permesso per questa operazione.');
    }

    /** Esito di SessionSwapService::request(). */
    protected function outcome(array $result): string
    {
        $icon = match ($result['status']) {
            'pending' => '⏳',
            'conflict' => '⚠️',
            default => '✅',
        };

        return $icon.' '.MessageFormatter::e($result['message']);
    }

    // ---------------------------------------------------------------------------------------------
    // Pulsanti
    // ---------------------------------------------------------------------------------------------

    protected function cb(string $action, string|int|null $arg = null): string
    {
        return static::code().':'.$action.($arg !== null ? ':'.$arg : '');
    }

    protected function button(string $text, string $action, string|int|null $arg = null): array
    {
        return ['text' => $text, 'callback_data' => $this->cb($action, $arg)];
    }

    protected function cancelButton(string $text = '✖ Annulla'): array
    {
        return $this->button($text, 'x');
    }

    /** Righe con i pulsanti «‹ Prima» / «Dopo ›» verso l'azione $action. */
    protected function navRow(string $action, int $page, bool $hasMore): array
    {
        $row = [];
        if ($page > 0) {
            $row[] = $this->button('‹ Prima', $action, $page - 1);
        }
        if ($hasMore) {
            $row[] = $this->button('Dopo ›', $action, $page + 1);
        }

        return $row ? [$row] : [];
    }

    // ---------------------------------------------------------------------------------------------
    // Cosa può fare l'utente
    // ---------------------------------------------------------------------------------------------

    /** Gruppi attivi per cui l'utente può gestire le sessioni (lo staff: tutti). */
    protected function manageableGroups(User $user): Collection
    {
        return $user->isStaff()
            ? Group::active()->orderBy('name')->get()
            : $user->managedGroups()->orderBy('groups.name')->get();
    }

    /** Sessione che l'utente può modificare (gate update-session), di un gruppo attivo. */
    protected function findManageableSession(Context $ctx, int $id): ?Event
    {
        $event = Event::with('group')->find($id);

        if (! $event
            || $event->type !== 'session'
            || ! $event->group?->is_active
            || ! Gate::forUser($ctx->user)->allows('update-session', $event)) {
            return null;
        }

        return $event;
    }

    /**
     * Come findManageableSession, ma lo staff può gestire anche assemblee ed eventi associativi
     * (gate manage-assemblies) e le sessioni di qualunque gruppo.
     */
    protected function findManageableEvent(Context $ctx, int $id): ?Event
    {
        $event = Event::with('group')->find($id);
        if (! $event) {
            return null;
        }

        if ($event->type !== 'session') {
            return Gate::forUser($ctx->user)->allows('manage-assemblies') ? $event : null;
        }

        return Gate::forUser($ctx->user)->allows('update-session', $event)
            && ($event->group?->is_active || $ctx->user->isStaff()) ? $event : null;
    }

    /** «YYYY-MM-DD» non nel passato, altrimenti null. */
    protected function validDate(?string $value): ?Carbon
    {
        if (! $value || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            $date = Carbon::createFromFormat('Y-m-d', $value, config('app.timezone'))->startOfDay();
        } catch (\Throwable) {
            return null;
        }

        return $date->toDateString() === $value && $date >= now(config('app.timezone'))->startOfDay() ? $date : null;
    }

    // ---------------------------------------------------------------------------------------------
    // Elenchi riusati dai flussi
    // ---------------------------------------------------------------------------------------------

    /**
     * Elenco delle prossime sessioni gestibili (azione dei pulsanti: «e»; pagine: «sp»).
     *
     * @return bool false (e flusso chiuso) se non ce ne sono
     */
    protected function showSessionPicker(Context $ctx, string $header, int $page = 0, bool $allTypes = false): bool
    {
        $page = max(0, $page);
        $user = $ctx->user;

        $query = Event::with('group')->where('start_time', '>=', now())->orderBy('start_time');

        // Con $allTypes lo staff vede anche assemblee ed eventi associativi e le sessioni di ogni gruppo.
        if (! ($allTypes && $user->isStaff())) {
            $query->where('type', 'session')->whereHas('group', fn ($g) => $g->where('is_active', true));

            if (! $user->isStaff()) {
                $query->whereIn('group_id', $this->manageableGroups($user)->pluck('id'));
            }
        }

        $items = $query->skip($page * self::PER_PAGE)->take(self::PER_PAGE + 1)->get();

        if ($items->isEmpty()) {
            $this->done($ctx, 'Non ci sono sessioni future che puoi gestire.');

            return false;
        }

        $hasMore = $items->count() > self::PER_PAGE;

        $rows = $items->take(self::PER_PAGE)->map(fn (Event $e) => [
            $this->button(Str::limit($this->shortDay($e->start_time).' · '.MessageFormatter::label($e), 58), 'e', $e->id),
        ])->values()->all();

        $rows = array_merge($rows, $this->navRow('sp', $page, $hasMore), [[$this->cancelButton()]]);

        $this->show($ctx, $header, $rows);

        return true;
    }

    /**
     * Giorni scegliibili nelle prossime 8 settimane (azione dei pulsanti: «d»; pagine: «dp»).
     * `day_mode` e `day_exclude` stanno nella conversazione: «free» = solo giorni con un posto libero,
     * «usable» = anche i giorni pieni (la richiesta resta in attesa), «rooms» = giorni con almeno una stanza
     * (assemblee), «any» = ogni giorno (eventi associativi). Con «rooms» e «any» l'etichetta non parla di posti.
     *
     * @return bool false (e flusso chiuso) se non ce ne sono
     */
    protected function showDayPicker(Context $ctx, TelegramConversation $conversation, string $header, int $page = 0): bool
    {
        $page = max(0, $page);
        $mode = (string) $conversation->value('day_mode', 'free');
        $days = $this->pickableDays($mode, $conversation->value('day_exclude'));

        if (! $days) {
            $this->done($ctx, 'Non ci sono giorni disponibili nelle prossime otto settimane.');

            return false;
        }

        $slice = array_slice($days, $page * self::PER_PAGE, self::PER_PAGE);
        $hasMore = count($days) > ($page + 1) * self::PER_PAGE;

        $buttons = array_map(fn (array $d) => $this->button($this->dayLabel($d, $mode), 'd', $d['date']), $slice);

        $rows = array_merge(array_chunk($buttons, 2), $this->navRow('dp', $page, $hasMore), [[$this->cancelButton()]]);

        $this->show($ctx, $header, $rows);

        return true;
    }

    /** @return list<array{date:string,capacity:int,occupied:int,free:int,over_capacity:bool,has_assembly:bool}> */
    protected function pickableDays(string $mode, ?string $exclude): array
    {
        $today = now(config('app.timezone'))->startOfDay();
        $days = app(CalendarScheduler::class)->dayAvailability($today, $today->copy()->addDays(55));

        return array_values(array_filter($days, fn (array $d) => ($mode === 'any' || $d['capacity'] > 0)
            && $d['date'] !== $exclude
            && ($mode !== 'free' || $d['free'] > 0)));
    }

    protected function dayLabel(array $day, string $mode = 'usable'): string
    {
        $label = $this->shortDay(Carbon::parse($day['date'], config('app.timezone')));

        if (in_array($mode, ['rooms', 'any'], true)) {
            return $label;
        }

        if ($day['free'] > 0) {
            return $label.' · '.($day['free'] === 1 ? '1 posto' : $day['free'].' posti');
        }

        return $label.' · pieno';
    }

    /** «Gio 3 dic» */
    protected function shortDay(\DateTimeInterface $date): string
    {
        return Str::ucfirst(MessageFormatter::local(Carbon::instance($date))->translatedFormat('D j M'));
    }
}
