<?php

namespace App\Actions;

use App\Models\Event;
use App\Models\User;
use App\Services\CalendarScheduler;
use App\Services\SessionSwapService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * Annulla una sessione / elimina un evento (staff o chi gestisce le sessioni del gruppo).
 * Annullare una sessione libera il posto: le richieste in attesa di quel giorno vengono eseguite.
 * Usata da EventController e dal bot Telegram. L'autorizzazione è verificata qui, per l'utente indicato.
 */
class CancelEvent
{
    public function __construct(private CalendarScheduler $scheduler, private SessionSwapService $swaps)
    {
    }

    /**
     * @return bool true se era una sessione (false per assemblee ed eventi associativi)
     *
     * @throws AuthorizationException
     */
    public function handle(Event $event, User $by): bool
    {
        Gate::forUser($by)->authorize('delete-event', $event);

        $isSession = $event->type === 'session';
        $day = $event->start_time->copy();

        $this->scheduler->withLock(fn () => $event->delete());

        if ($isSession) {
            $this->swaps->fulfillWaiting($day);
        }

        return $isSession;
    }
}
