<?php

namespace App\Services\Telegram;

use App\Models\Event;
use App\Models\SessionSwapRequest;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Costruisce i testi (HTML di Telegram) e i pulsanti dei messaggi del bot.
 * Ogni metodo `notifica` restituisce ['text' => string, 'keyboard' => ?array, 'silent' => bool].
 * Date e orari sono sempre mostrati nel fuso dell'app (Europe/Rome), in italiano.
 */
class MessageFormatter
{
    private const TYPES = [
        'session' => ['noun' => 'sessione', 'end' => 'a', 'icon' => '🆕'],
        'assembly' => ['noun' => 'assemblea', 'end' => 'a', 'icon' => '📢'],
        'association_event' => ['noun' => 'evento associativo', 'end' => 'o', 'icon' => '🎉'],
    ];

    // ---------------------------------------------------------------------------------------------
    // Notifiche nel gruppo
    // ---------------------------------------------------------------------------------------------

    public static function created(Event $event): array
    {
        $t = self::info($event);

        $text = $t['icon'].' <b>'.Str::ucfirst('nuov'.$t['end'].' '.$t['noun']).'</b>'
            ."\n<i>".self::e(self::label($event)).'</i>'
            ."\n".self::day($event->start_time).', '.self::time($event->start_time, $event->end_time);

        return [
            'text' => $text,
            'keyboard' => self::keyboard([self::button('Apri sul sito', route('events.show', $event))]),
            'silent' => false,
        ];
    }

    public static function cancelled(Event $event): array
    {
        $t = self::info($event);

        $text = '❌ <b>'.Str::ucfirst($t['noun'].' annullat'.$t['end']).'</b>'
            ."\n<i>".self::e(self::label($event)).'</i>, '.self::day($event->start_time);

        if ($event->type === 'session') {
            $text .= "\nIl posto è libero.";
        } else {
            $text .= ', '.self::time($event->start_time, $event->end_time);
        }

        return [
            'text' => $text,
            'keyboard' => self::keyboard([
                // Se il giorno è ancora futuro, chi gestisce sessioni può occupare subito il posto liberato.
                $event->type === 'session' && $event->start_time >= now()->startOfDay()
                    ? self::botLink('Proponi una sessione per questo giorno', 'new_'.self::local($event->start_time)->toDateString())
                    : null,
                self::button('Apri il calendario', route('calendar.index')),
            ]),
            'silent' => false,
        ];
    }

    public static function moved(Event $event, CarbonInterface $oldStart, CarbonInterface $oldEnd, ?string $reason = null): array
    {
        $t = self::info($event);

        $text = '🔁 <b>'.Str::ucfirst($t['noun'].' spostat'.$t['end']).'</b>'
            ."\n<i>".self::e(self::label($event)).'</i>: '.self::change($event, $oldStart, $oldEnd);

        if ($reason) {
            $text .= "\nMotivo: ".self::e($reason);
        }

        return [
            'text' => $text,
            'keyboard' => self::keyboard([self::button('Apri sul sito', route('events.show', $event))]),
            'silent' => true,
        ];
    }

    /** Scambio tra due gruppi: un solo messaggio per entrambe le sessioni. */
    public static function swapped(Event $a, CarbonInterface $oldStartA, CarbonInterface $oldEndA, Event $b, CarbonInterface $oldStartB, CarbonInterface $oldEndB): array
    {
        $text = '🤝 <b>Scambio tra gruppi</b>'
            ."\n<i>".self::e(self::label($a)).'</i>: '.self::change($a, $oldStartA, $oldEndA)
            ."\n<i>".self::e(self::label($b)).'</i>: '.self::change($b, $oldStartB, $oldEndB);

        return [
            'text' => $text,
            'keyboard' => self::keyboard([self::button('Apri il calendario', route('calendar.index'))]),
            'silent' => true,
        ];
    }

    public static function pendingRequest(SessionSwapRequest $request): array
    {
        $group = $request->group?->name ?? 'Un gruppo';
        $label = $request->event ? self::label($request->event) : 'sessione';

        $text = '🤝 <b>Richiesta in attesa</b>'
            ."\nIl gruppo <i>".self::e($group).'</i> vorrebbe spostare «'.self::e($label).'» a '.self::day($request->target_date)
            .', ma il giorno è pieno. Per sbloccarla serve che un gruppo di quel giorno proponga uno scambio.';

        return [
            'text' => $text,
            'keyboard' => self::keyboard([
                self::botLink('Offri scambio', 'swap_'.$request->id),
                self::button('Richieste in attesa', route('swap-requests.index')),
            ]),
            'silent' => true,
        ];
    }

    public static function importSummary(int $sessions, int $others, CarbonInterface $from, CarbonInterface $to): array
    {
        $parts = [];
        if ($sessions > 0) {
            $parts[] = $sessions === 1 ? '1 sessione' : "{$sessions} sessioni";
        }
        if ($others > 0) {
            $parts[] = $others === 1 ? '1 tra assemblee ed eventi associativi' : "{$others} tra assemblee ed eventi associativi";
        }

        $text = '📥 <b>Calendario aggiornato</b>'
            ."\nAggiunti al calendario: ".implode(' e ', $parts)
            .', dal '.self::day($from).' al '.self::day($to).'.';

        return [
            'text' => $text,
            'keyboard' => self::keyboard([self::button('Apri il calendario', route('calendar.index'))]),
            'silent' => true,
        ];
    }

    /** Spiegazione breve del motivo di uno spostamento (dal contesto del log). */
    public static function reasonText(?string $reason): ?string
    {
        return match ($reason) {
            'direct_move' => 'cambio giorno diretto',
            'waiting_request' => 'si è liberato un posto',
            default => null,
        };
    }

    // ---------------------------------------------------------------------------------------------
    // Pezzi riusati anche dai comandi
    // ---------------------------------------------------------------------------------------------

    public static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function local(CarbonInterface $date): Carbon
    {
        return Carbon::instance($date)->setTimezone(config('app.timezone'))->locale('it');
    }

    /** "giovedì 26 novembre" */
    public static function day(CarbonInterface $date): string
    {
        return self::local($date)->translatedFormat('l j F');
    }

    /** "21:30–00:00" */
    public static function time(CarbonInterface $start, CarbonInterface $end): string
    {
        return self::local($start)->format('H:i').'–'.self::local($end)->format('H:i');
    }

    /** Come il feed del sito: «Gruppo · Titolo», senza ripetere il nome se coincide con il titolo. */
    public static function label(Event $event): string
    {
        $group = $event->type === 'session' ? $event->group?->name : null;

        return $group && $group !== $event->title ? $group.' · '.$event->title : $event->title;
    }

    /** "Settimana dal 30 novembre al 6 dicembre 2026" */
    public static function weekLabel(CarbonInterface $start, CarbonInterface $end): string
    {
        $s = self::local($start);
        $e = self::local($end);

        if ($s->year !== $e->year) {
            return 'Settimana dal '.$s->translatedFormat('j F Y').' al '.$e->translatedFormat('j F Y');
        }
        if ($s->month !== $e->month) {
            return 'Settimana dal '.$s->translatedFormat('j F').' al '.$e->translatedFormat('j F Y');
        }

        return 'Settimana dal '.$s->day.' al '.$e->translatedFormat('j F Y');
    }

    /** Pulsante con link, oppure null se l'URL non è utilizzabile da Telegram. */
    public static function button(string $text, string $url): ?array
    {
        return self::safeUrl($url) ? ['text' => $text, 'url' => $url] : null;
    }

    /**
     * Pulsante che apre la chat privata con il bot e gli passa $payload (`/start <payload>`), oppure null se
     * TELEGRAM_BOT_USERNAME non è configurato. Il payload ammette solo A-Z a-z 0-9 _ - (max 64 caratteri).
     */
    public static function botLink(string $text, string $payload): ?array
    {
        $bot = config('services.telegram.bot_username');

        return blank($bot) ? null : self::button($text, 'https://t.me/'.ltrim($bot, '@').'?start='.$payload);
    }

    /** Tastiera inline con un pulsante per riga (i null vengono saltati); null se non resta nulla. */
    public static function keyboard(array $buttons): ?array
    {
        $rows = [];
        foreach ($buttons as $button) {
            if ($button) {
                $rows[] = [$button];
            }
        }

        return $rows ? ['inline_keyboard' => $rows] : null;
    }

    /**
     * Telegram rifiuta l'INTERO messaggio se un pulsante ha un URL non valido (es. localhost in sviluppo):
     * in quel caso il pulsante si omette.
     */
    public static function safeUrl(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (! $host) {
            return false;
        }
        $host = strtolower($host);

        return ! in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true)
            && ! str_ends_with($host, '.local')
            && ! str_ends_with($host, '.localhost');
    }

    /**
     * Divide un elenco di righe in messaggi che non superano il limite di Telegram (4096 caratteri).
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    public static function chunk(array $lines, int $limit = 3800): array
    {
        $chunks = [];
        $current = '';

        foreach ($lines as $line) {
            $candidate = $current === '' ? $line : $current."\n".$line;
            if ($current !== '' && mb_strlen($candidate) > $limit) {
                $chunks[] = $current;
                $current = $line;
            } else {
                $current = $candidate;
            }
        }
        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }

    // ---------------------------------------------------------------------------------------------

    private static function info(Event $event): array
    {
        return self::TYPES[$event->type] ?? self::TYPES['session'];
    }

    /** "da venerdì 27 novembre a giovedì 26 novembre (orario invariato)" oppure solo orario se cambia nello stesso giorno. */
    private static function change(Event $event, CarbonInterface $oldStart, CarbonInterface $oldEnd): string
    {
        $os = self::local($oldStart);
        $oe = self::local($oldEnd);
        $ns = self::local($event->start_time);
        $ne = self::local($event->end_time);

        if ($os->toDateString() === $ns->toDateString()) {
            return 'da '.self::time($os, $oe).' a '.self::time($ns, $ne).' ('.self::day($ns).')';
        }

        $sameTime = $os->format('H:i') === $ns->format('H:i') && $oe->format('H:i') === $ne->format('H:i');

        return 'da '.self::day($os).' a '.self::day($ns).($sameTime ? ' (orario invariato)' : ', '.self::time($ns, $ne));
    }
}
