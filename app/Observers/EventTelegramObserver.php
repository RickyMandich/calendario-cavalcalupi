<?php

namespace App\Observers;

use App\Models\Event;
use App\Services\Telegram\MessageFormatter;
use App\Services\Telegram\TelegramNotifier;
use Carbon\Carbon;

/**
 * Notifiche Telegram nel gruppo per creazione, spostamento e annullamento di sessioni, assemblee ed eventi.
 * È separato da EventObserver (storico modifiche) e passa sempre da TelegramNotifier, che invia dopo il commit.
 * Le modifiche di solo titolo/descrizione non generano messaggi.
 */
class EventTelegramObserver
{
    /**
     * Primo evento di uno scambio, in attesa del secondo (un solo messaggio per scambio).
     *
     * @var array<string, array{event: Event, old_start: Carbon, old_end: Carbon, at: int}>
     */
    private static array $swapBuffer = [];

    public function __construct(private TelegramNotifier $notifier)
    {
    }

    public function created(Event $event): void
    {
        if (! $this->active()) {
            return;
        }

        $event->loadMissing('group');
        $this->notifier->send(MessageFormatter::created($event));
    }

    public function updated(Event $event): void
    {
        if (! $this->active() || ! $event->wasChanged(['start_time', 'end_time'])) {
            return;
        }

        $event->loadMissing('group');

        $oldStart = Carbon::parse($event->getOriginal('start_time'));
        $oldEnd = Carbon::parse($event->getOriginal('end_time'));
        $context = $event->logContext ?? [];

        if (($context['reason'] ?? null) === 'swap') {
            $this->handleSwap($event, $oldStart, $oldEnd, $context);

            return;
        }

        $this->notifier->send(MessageFormatter::moved(
            $event,
            $oldStart,
            $oldEnd,
            MessageFormatter::reasonText($context['reason'] ?? null),
        ));
    }

    public function deleted(Event $event): void
    {
        // Annullare un evento già concluso non interessa a nessuno.
        if (! $this->active() || $event->end_time < now()) {
            return;
        }

        $event->loadMissing('group');
        $this->notifier->send(MessageFormatter::cancelled($event));
    }

    /**
     * Uno scambio salva due eventi uno dopo l'altro nella stessa transazione: il primo viene tenuto in memoria,
     * il secondo compone il messaggio unico. Se la transazione fallisce dopo il primo, non parte nulla.
     */
    private function handleSwap(Event $event, Carbon $oldStart, Carbon $oldEnd, array $context): void
    {
        $key = implode('-', collect($context['request_ids'] ?? [])->sort()->values()->all());
        $other = self::$swapBuffer[$key] ?? null;

        $isPartner = $other
            && $other['event']->id === ($context['swap_with_event_id'] ?? null)
            && time() - $other['at'] < 30;

        if ($isPartner) {
            unset(self::$swapBuffer[$key]);
            $this->notifier->send(MessageFormatter::swapped(
                $other['event'], $other['old_start'], $other['old_end'],
                $event, $oldStart, $oldEnd,
            ));

            return;
        }

        self::$swapBuffer[$key] = ['event' => $event, 'old_start' => $oldStart, 'old_end' => $oldEnd, 'at' => time()];
    }

    private function active(): bool
    {
        return $this->notifier->enabled() && ! TelegramNotifier::isMuted();
    }
}
