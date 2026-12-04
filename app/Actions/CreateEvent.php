<?php

namespace App\Actions;

use App\Exceptions\SchedulingException;
use App\Models\Event;
use App\Models\Group;
use App\Models\User;
use App\Services\CalendarScheduler;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * Crea una sessione, un'assemblea o un evento associativo: stesse regole del form del sito.
 * Usata da EventController e dal bot Telegram. L'autorizzazione è verificata qui, per l'utente indicato.
 */
class CreateEvent
{
    public function __construct(private CalendarScheduler $scheduler)
    {
    }

    /**
     * @param  array  $data  title, description?, type, start_time, end_time, group_id? (già validati nella forma)
     *
     * @throws SchedulingException regola del calendario violata o gruppo non attivo (campo `group_id`)
     * @throws AuthorizationException
     */
    public function handle(array $data, User $by): Event
    {
        if (in_array($data['type'], ['assembly', 'association_event'], true)) {
            Gate::forUser($by)->authorize('manage-assemblies');
            $data['group_id'] = null;
        } else {
            $group = Group::findOrFail($data['group_id']);
            if (! $group->is_active) {
                throw new SchedulingException('Non è possibile creare sessioni per gruppi non attivi.', 'group_id');
            }
            Gate::forUser($by)->authorize('manage-group-sessions', $group);
        }

        return $this->scheduler->createEvent($data, $by);
    }
}
