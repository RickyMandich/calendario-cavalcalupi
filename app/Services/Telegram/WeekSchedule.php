<?php

namespace App\Services\Telegram;

use App\Models\Event;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * Testo di /settimana: gli eventi della settimana corrente (lunedì-domenica) raggruppati per giorno.
 */
class WeekSchedule
{
    /**
     * @param  User|null  $mine  se presente, solo le sessioni dei suoi gruppi attivi (più assemblee ed eventi associativi,
     *                           come il filtro «i miei gruppi» del sito)
     * @return list<string> uno o più messaggi (HTML), ciascuno entro il limite di Telegram
     */
    public function messages(?User $mine = null): array
    {
        $tz = config('app.timezone');
        $start = now($tz)->startOfWeek(Carbon::MONDAY);
        $end = $start->copy()->endOfWeek(Carbon::SUNDAY);

        $query = Event::with('group')
            ->where('start_time', '>=', $start)
            ->where('start_time', '<=', $end)
            ->orderBy('start_time');

        if ($mine) {
            $groupIds = $mine->groups()->where('groups.is_active', true)->pluck('groups.id')->all();

            $query->where(function ($q) use ($groupIds) {
                $q->where(fn ($s) => $s->where('type', 'session')->whereIn('group_id', $groupIds))
                    ->orWhereIn('type', ['assembly', 'association_event']);
            });
        }

        $events = $query->get();

        $lines = ['📅 <b>'.MessageFormatter::weekLabel($start, $end).'</b>'.($mine ? ' · i miei gruppi' : '')];

        if ($events->isEmpty()) {
            $lines[] = 'Nessuna sessione in programma questa settimana.';
        }

        foreach ($events->groupBy(fn (Event $e) => MessageFormatter::local($e->start_time)->toDateString()) as $dayEvents) {
            $lines[] = '';
            $lines[] = '<b>'.Str::ucfirst(MessageFormatter::day($dayEvents->first()->start_time)).'</b>';

            foreach ($dayEvents as $event) {
                $time = MessageFormatter::time($event->start_time, $event->end_time);
                $label = MessageFormatter::e(MessageFormatter::label($event));

                $lines[] = match ($event->type) {
                    'assembly' => "📢 {$time} · {$label}",
                    'association_event' => "🎉 {$time} · {$label}",
                    default => "• {$time} · {$label}",
                };
            }
        }

        $url = route('calendar.index');
        if (MessageFormatter::safeUrl($url)) {
            $lines[] = '';
            $lines[] = '<a href="'.MessageFormatter::e($url).'">Calendario completo</a>';
        }

        return MessageFormatter::chunk($lines);
    }
}
