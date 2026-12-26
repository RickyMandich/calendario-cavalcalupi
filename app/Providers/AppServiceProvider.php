<?php

namespace App\Providers;

use App\Models\KeyBunch;
use App\Models\Event;
use App\Models\Group;
use App\Models\Report;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Email di verifica in italiano
        VerifyEmail::toMailUsing(function (object $notifiable, string $url) {
            return (new MailMessage)
                ->subject('Verifica il tuo indirizzo email')
                ->greeting('Ciao '.$notifiable->name.',')
                ->line('Conferma il tuo indirizzo email per poter essere assegnato ai gruppi e usare il feed ICS personale.')
                ->action('Verifica email', $url)
                ->line('Se non ti sei registrato tu, ignora questo messaggio.');
        });

        // Email di reimpostazione password in italiano
        ResetPassword::toMailUsing(function (object $notifiable, string $token) {
            $url = route('password.reset', ['token' => $token, 'email' => $notifiable->getEmailForPasswordReset()]);

            return (new MailMessage)
                ->subject('Reimposta la password')
                ->greeting('Ciao '.$notifiable->name.',')
                ->line('È stata richiesta la reimpostazione della password del tuo account.')
                ->action('Scegli la password', $url)
                ->line('Il link vale 60 minuti. Se non l\'hai chiesto, ignora questo messaggio: la password resta quella di prima.');
        });

        // Log Viewer authorization - ADMIN only
        Gate::define('viewLogViewer', function (?User $user) {
            return $user !== null && $user->hasRole('ADMIN');
        });

        // Gate riservati allo staff (ADMIN o CD, stessi poteri)
        Gate::define('manage-groups', fn (User $user) => $user->isStaff());
        Gate::define('manage-assemblies', fn (User $user) => $user->isStaff());
        Gate::define('manage-users', fn (User $user) => $user->isStaff());
        Gate::define('manage-rooms', fn (User $user) => $user->isStaff());
        Gate::define('import-calendar', fn (User $user) => $user->isStaff());
        Gate::define('manage-reports', fn (User $user) => $user->isStaff());

        // Mazzi di chiavi della sede: il CD li gestisce; presta il proprietario; restituisce proprietario o possessore
        Gate::define('manage-key-bunches', fn (User $user) => $user->isStaff());
        Gate::define('delegate-key-bunch', fn (User $user, KeyBunch $bunch) => $user->isStaff() || $bunch->owner_id === $user->id);
        Gate::define('return-key-bunch', fn (User $user, KeyBunch $bunch) => $user->isStaff()
            || $bunch->owner_id === $user->id
            || $bunch->holder_id === $user->id);

        // Segnalazioni: le gestisce l'Admin (tutte) o il CD (solo le non tecniche, cioè le domande);
        // le vede anche chi le ha scritte, che risponde finché sono aperte
        Gate::define('handle-report', fn (User $user, Report $report) => $report->canBeHandledBy($user));
        // Copia del testo per Claude: solo Admin e solo per le segnalazioni che richiedono un intervento sul codice
        Gate::define('copy-report-brief', fn (User $user, Report $report) => $user->hasRole('ADMIN') && $report->isTechnical());
        Gate::define('view-report', fn (User $user, Report $report) => $report->user_id === $user->id || $report->canBeHandledBy($user));
        Gate::define('comment-report', function (User $user, Report $report) {
            return $report->canBeHandledBy($user) || ($report->user_id === $user->id && ! $report->isClosed());
        });

        // Permesso "gestione sessioni" per gruppo (staff sempre; altri solo se assegnato in quel gruppo)
        Gate::define('manage-group-sessions', fn (User $user, Group $group) => $user->canManageSessionsOf($group));

        // Modifica/spostamento di una sessione
        Gate::define('update-session', function (User $user, Event $event) {
            if ($user->isStaff()) {
                return true;
            }

            if ($event->type !== 'session' || ! $event->group_id) {
                return false;
            }

            return $user->canManageSessionsOf($event->group_id);
        });

        // Eliminazione evento: staff, oppure chi gestisce le sessioni del gruppo
        Gate::define('delete-event', function (User $user, Event $event) {
            if ($user->isStaff()) {
                return true;
            }

            if ($event->type !== 'session' || ! $event->group_id) {
                return false;
            }

            return $user->canManageSessionsOf($event->group_id);
        });
    }
}
