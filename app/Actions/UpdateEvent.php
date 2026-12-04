<?php

namespace App\Actions;

use App\Exceptions\SchedulingException;
use App\Models\Event;
use App\Models\Group;
use App\Models\User;
use App\Services\CalendarScheduler;
use App\Services\SessionSwapService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * Modifica (titolo, descrizione e, per lo staff, giorno/orario/gruppo) di un evento: stesse regole del form
 * del sito. Se una sessione lascia un giorno, chi era in attesa di quel posto può passare.
 * Usata da EventController e dal bot Telegram. L'autorizzazione è verificata qui, per l'utente indicato.
 */
class UpdateEvent
{
    public function __construct(private CalendarScheduler $scheduler, private SessionSwapService $swaps)
    {
    }

    /**
     * @param  array  $data  anche solo alcuni campi (es. ['title' => '...'])
     *
     * @throws SchedulingException regola del calendario violata o gruppo non attivo (campo `group_id`)
     * @throws AuthorizationException
     */
    public function handle(Event $event, array $data, User $by): Event
    {
        if ($event->type === 'session') {
            Gate::forUser($by)->authorize('update-session', $event);
        } else {
            Gate::forUser($by)->authorize('manage-assemblies');
        }

        if (isset($data['group_id'])) {
            $group = Group::findOrFail($data['group_id']);
            if (! $group->is_active) {
                throw new SchedulingException('Il gruppo selezionato non è attivo.', 'group_id');
            }
        }

        $oldStart = $event->start_time->copy();

        $event = $this->scheduler->updateEvent($event, $data, $by);

        // Se la sessione ha lasciato un giorno, chi era in attesa di quel posto può passare.
        if ($event->type === 'session' && $oldStart->toDateString() !== $event->start_time->toDateString()) {
            $this->swaps->fulfillWaiting($oldStart);
        }

        return $event;
    }
}
