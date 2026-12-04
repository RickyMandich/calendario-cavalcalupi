<?php

namespace App\Telegram\Flows;

use App\Actions\CreateEvent;
use App\Exceptions\SchedulingException;
use App\Models\Group;
use App\Models\TelegramConversation;
use App\Models\User;
use App\Services\CalendarScheduler;
use App\Services\Telegram\MessageFormatter;
use App\Telegram\Context;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * /nuova: crea una sessione. Passi: gruppo (saltato se ce n'è uno solo) → giorno con posto libero → orario →
 * titolo → conferma. Con $presetDate (pulsante «Proponi una sessione per questo giorno» del gruppo) il giorno è già scelto.
 * Le regole (capienza, assemblee, permessi) le applica App\Actions\CreateEvent, le stesse del form del sito.
 *
 * Le sottoclassi NewAssemblyFlow (/assemblea) e NewAssociationEventFlow (/evento) cambiano solo i «ganci»
 * protetti qui sotto: tipo di evento, se serve un gruppo, quali giorni proporre, chi può usarlo, i testi.
 */
class NewSessionFlow extends Flow
{
    /** Orario predefinito: come l'import del calendario. */
    public const DEFAULT_START = '21:30';

    public const DEFAULT_END = '00:00';

    public static function code(): string
    {
        return 'n';
    }

    // -- Ganci per le sottoclassi -----------------------------------------------------------------

    protected function type(): string
    {
        return 'session';
    }

    protected function usesGroups(): bool
    {
        return true;
    }

    protected function heading(): string
    {
        return 'Nuova sessione';
    }

    protected function subject(): string
    {
        return 'la sessione';
    }

    protected function createdText(): string
    {
        return 'Sessione creata';
    }

    /** Quali giorni proporre (vedi Flow::showDayPicker): free | usable | rooms | any. */
    protected function dayMode(): string
    {
        return 'free';
    }

    protected function dayPrompt(): string
    {
        return 'Per quale giorno? Ti mostro i giorni con un posto libero.';
    }

    protected function unavailableText(): string
    {
        return 'Il giorno scelto non ha più posti liberi.';
    }

    /** Il giorno scelto è ancora utilizzabile? (la verifica finale resta a CreateEvent) */
    protected function dayAcceptable(Carbon $day): bool
    {
        return app(CalendarScheduler::class)->freeSlotsOn($day) > 0;
    }

    protected function hasDefaultTime(): bool
    {
        return true;
    }

    /** Motivo per cui $user non può usare il comando, o null. */
    protected function denial(User $user): ?string
    {
        return null;
    }

    // ---------------------------------------------------------------------------------------------

    public function handle(Context $ctx, string $args = ''): void
    {
        $this->start($ctx);
    }

    public function start(Context $ctx, ?string $presetDate = null): void
    {
        if ($message = $this->denial($ctx->user)) {
            $ctx->reply($message);

            return;
        }

        $preset = $this->validDate($presetDate)?->toDateString();

        if (! $this->usesGroups()) {
            $this->proceed($ctx, $this->begin($ctx, 'date', ['date' => $preset]));

            return;
        }

        $groups = $this->manageableGroups($ctx->user);

        if ($groups->isEmpty()) {
            $ctx->reply('Non puoi creare sessioni: serve il permesso «gestione sessioni» per un gruppo (lo assegna il CD).');

            return;
        }

        $conversation = $this->begin($ctx, 'group', ['date' => $preset]);

        if ($groups->count() === 1) {
            $this->afterGroup($ctx, $conversation, $groups->first());

            return;
        }

        $rows = $groups->map(fn (Group $g) => [$this->button($g->name, 'g', $g->id)])->values()->all();
        $rows[] = [$this->cancelButton()];

        $this->show($ctx, 'Per quale gruppo vuoi creare la sessione?', $rows);
    }

    protected function onCallback(Context $ctx, string $action, ?string $arg): void
    {
        $conversation = $this->requireConversation($ctx);
        if (! $conversation) {
            return;
        }

        match ($action) {
            'g' => $this->pickGroup($ctx, $conversation, (int) $arg),
            'dp' => $this->expect($ctx, $conversation, 'date') ? $this->showDays($ctx, $conversation, (int) $arg) : null,
            'd' => $this->pickDay($ctx, $conversation, $arg),
            't' => $this->useDefaultTime($ctx, $conversation),
            'tt' => $this->useGroupNameAsTitle($ctx, $conversation),
            'ok' => $this->create($ctx, $conversation),
            default => $ctx->answer(),
        };
    }

    public function text(Context $ctx, TelegramConversation $conversation): void
    {
        if ($conversation->step === 'time') {
            $times = $this->parseTimes($ctx->text);
            if (! $times) {
                $ctx->reply('Non ho capito l\'orario. Scrivilo così: 21:00-23:30');

                return;
            }
            $conversation->advance('title', ['start' => $times[0], 'end' => $times[1]]);
            $this->askTitle($ctx, $conversation);

            return;
        }

        if ($conversation->step === 'title') {
            $title = trim($ctx->text);
            if ($title === '' || mb_strlen($title) > 255) {
                $ctx->reply('Il titolo deve avere da 1 a 255 caratteri. Riprova.');

                return;
            }
            $conversation->advance('confirm', ['title' => $title]);
            $this->askConfirmation($ctx, $conversation);

            return;
        }

        parent::text($ctx, $conversation);
    }

    // ---------------------------------------------------------------------------------------------

    private function pickGroup(Context $ctx, TelegramConversation $conversation, int $groupId): void
    {
        if (! $this->usesGroups() || ! $this->expect($ctx, $conversation, 'group')) {
            return;
        }

        $group = $this->manageableGroups($ctx->user)->firstWhere('id', $groupId);
        if (! $group) {
            $this->alert($ctx, 'Non puoi creare sessioni per questo gruppo.');

            return;
        }

        $this->afterGroup($ctx, $conversation, $group);
    }

    private function afterGroup(Context $ctx, TelegramConversation $conversation, Group $group): void
    {
        $conversation->advance('date', ['group_id' => $group->id, 'group_name' => $group->name]);

        $this->proceed($ctx, $conversation);
    }

    /** Con il giorno già scelto (e ancora utilizzabile) si passa all'orario, altrimenti si propone l'elenco dei giorni. */
    private function proceed(Context $ctx, TelegramConversation $conversation): void
    {
        $preset = $conversation->value('date');

        if ($preset && $this->dayAcceptable(Carbon::parse($preset, config('app.timezone')))) {
            $conversation->advance('time');
            $this->askTime($ctx, $conversation);

            return;
        }

        if ($preset) {
            $conversation->advance('date', ['date' => null]);
        }

        $this->showDays($ctx, $conversation, 0, $preset ? $this->unavailableText().' ' : '');
    }

    private function showDays(Context $ctx, TelegramConversation $conversation, int $page, string $prefix = ''): void
    {
        $conversation->advance('date', ['day_mode' => $this->dayMode(), 'day_exclude' => null]);

        $this->showDayPicker($ctx, $conversation, $prefix.$this->dayPrompt(), $page);
    }

    private function pickDay(Context $ctx, TelegramConversation $conversation, ?string $value): void
    {
        if (! $this->expect($ctx, $conversation, 'date')) {
            return;
        }

        $date = $this->validDate($value);
        if (! $date || ! $this->dayAcceptable($date)) {
            $this->alert($ctx, $this->unavailableText());

            return;
        }

        $conversation->advance('time', ['date' => $date->toDateString()]);
        $this->askTime($ctx, $conversation);
    }

    private function askTime(Context $ctx, TelegramConversation $conversation): void
    {
        $day = MessageFormatter::day(Carbon::parse($conversation->value('date'), config('app.timezone')));

        if (! $this->hasDefaultTime()) {
            $this->show(
                $ctx,
                "Giorno scelto: <b>{$day}</b>.\nChe orario? Scrivilo qui sotto, ad esempio 15:00-18:00.",
                [[$this->cancelButton()]]
            );

            return;
        }

        $default = self::DEFAULT_START.'–'.self::DEFAULT_END;

        $this->show(
            $ctx,
            "Giorno scelto: <b>{$day}</b>.\nChe orario? Il predefinito è {$default}. Se è diverso scrivilo qui sotto, ad esempio 21:00-23:30.",
            [[$this->button("Predefinito {$default}", 't')], [$this->cancelButton()]]
        );
    }

    private function useDefaultTime(Context $ctx, TelegramConversation $conversation): void
    {
        if (! $this->hasDefaultTime() || ! $this->expect($ctx, $conversation, 'time')) {
            return;
        }

        $conversation->advance('title', ['start' => self::DEFAULT_START, 'end' => self::DEFAULT_END]);
        $this->askTitle($ctx, $conversation);
    }

    private function askTitle(Context $ctx, TelegramConversation $conversation): void
    {
        $prompt = 'Che titolo ha '.$this->subject().'? Scrivilo qui sotto.';

        if (! $this->usesGroups()) {
            $this->show($ctx, $prompt, [[$this->cancelButton()]]);

            return;
        }

        $group = (string) $conversation->value('group_name');

        $this->show($ctx, $prompt, [
            [$this->button('Usa «'.mb_strimwidth($group, 0, 40, '…').'»', 'tt')],
            [$this->cancelButton()],
        ]);
    }

    private function useGroupNameAsTitle(Context $ctx, TelegramConversation $conversation): void
    {
        if (! $this->usesGroups() || ! $this->expect($ctx, $conversation, 'title')) {
            return;
        }

        $conversation->advance('confirm', ['title' => $conversation->value('group_name')]);
        $this->askConfirmation($ctx, $conversation);
    }

    private function askConfirmation(Context $ctx, TelegramConversation $conversation): void
    {
        [$start, $end] = $this->times($conversation);

        $text = '<b>'.$this->heading().'</b>';
        if ($this->usesGroups()) {
            $text .= "\nGruppo: ".MessageFormatter::e((string) $conversation->value('group_name'));
        }
        $text .= "\nTitolo: ".MessageFormatter::e((string) $conversation->value('title'))
            ."\nGiorno: ".MessageFormatter::day($start)
            ."\nOrario: ".MessageFormatter::time($start, $end)
            ."\n\nConfermi?";

        $this->show($ctx, $text, [[$this->button('✅ Conferma', 'ok')], [$this->cancelButton()]]);
    }

    private function create(Context $ctx, TelegramConversation $conversation): void
    {
        if (! $this->expect($ctx, $conversation, 'confirm')) {
            return;
        }

        [$start, $end] = $this->times($conversation);

        $data = [
            'title' => (string) $conversation->value('title'),
            'type' => $this->type(),
            'start_time' => $start,
            'end_time' => $end,
        ];
        if ($this->usesGroups()) {
            $data['group_id'] = (int) $conversation->value('group_id');
        }

        try {
            $event = app(CreateEvent::class)->handle($data, $ctx->user);
        } catch (SchedulingException|AuthorizationException $e) {
            $this->failure($ctx, $e);

            return;
        }

        $event->loadMissing('group');

        $this->done($ctx, '✅ '.$this->createdText().': <i>'.MessageFormatter::e(MessageFormatter::label($event)).'</i>, '
            .MessageFormatter::day($event->start_time).', '.MessageFormatter::time($event->start_time, $event->end_time).'.');
    }

    /** @return array{0: Carbon, 1: Carbon} inizio e fine; se la fine non è dopo l'inizio finisce il giorno dopo (es. 21:30–00:00) */
    private function times(TelegramConversation $conversation): array
    {
        $tz = config('app.timezone');
        $date = $conversation->value('date');

        $start = Carbon::parse($date.' '.$conversation->value('start'), $tz);
        $end = Carbon::parse($date.' '.$conversation->value('end'), $tz);
        if ($end <= $start) {
            $end->addDay();
        }

        return [$start, $end];
    }

    /** «21:00-23:30» → ['21:00', '23:30'], null se non valido. */
    private function parseTimes(string $text): ?array
    {
        if (! preg_match('/^(\d{1,2})[:.](\d{2})\s*[-–—]\s*(\d{1,2})[:.](\d{2})$/u', trim($text), $m)) {
            return null;
        }

        [$h1, $m1, $h2, $m2] = [(int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4]];
        if ($h1 > 23 || $h2 > 23 || $m1 > 59 || $m2 > 59 || ($h1 === $h2 && $m1 === $m2)) {
            return null;
        }

        return [sprintf('%02d:%02d', $h1, $m1), sprintf('%02d:%02d', $h2, $m2)];
    }
}
