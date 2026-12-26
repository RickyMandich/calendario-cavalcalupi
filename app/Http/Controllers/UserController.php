<?php

namespace App\Http\Controllers;

use App\Models\SessionSwapRequest;
use App\Models\User;
use App\Notifications\AccountInvitation;
use App\Services\Telegram\TelegramLinker;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;
use Illuminate\View\View;

class UserController extends Controller
{
    /**
     * Show the user management page.
     */
    public function index(Request $request): View
    {
        Gate::authorize('manage-users');

        $query = $request->query('q');
        $users = User::with(['roles', 'telegramLink'])
            ->when($query, fn($q) => $q->where('name', 'like', "%{$query}%")
                ->orWhere('email', 'like', "%{$query}%"))
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();

        return view('admin.users.index', compact('users', 'query'));
    }

    /** Modulo «Nuovo utente». */
    public function create(): View
    {
        Gate::authorize('manage-users');

        return view('admin.users.create');
    }

    /**
     * Crea l'account al posto della persona: Membro, email non confermata, password casuale.
     * La persona sceglie la sua dal link di invito.
     */
    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage-users');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
        ]);

        $user = DB::transaction(function () use ($validated) {
            $user = User::create($validated + ['password' => Str::random(40)]);
            $user->forceFill(['invited_at' => now()])->save();

            Role::firstOrCreate(['name' => 'Membro', 'guard_name' => 'web']);
            $user->assignRole('Membro');

            return $user;
        });

        Log::info('Utente creato dallo staff', ['by' => $request->user()->id, 'user' => $user->id]);

        $message = $this->sendConfirmation($user)
            ? "Utente {$user->name} creato: invito inviato a {$user->email}."
            : "Utente {$user->name} creato, ma non è stato possibile inviare l'invito: riprova con «Reinvia mail».";

        return redirect()->route('admin.users.index')->with('success', $message);
    }

    /** Modulo «Modifica» (nome ed email). Il proprio account si modifica dal Profilo. */
    public function edit(Request $request, User $user): View|RedirectResponse
    {
        Gate::authorize('manage-users');

        if ($user->is($request->user())) {
            return redirect()->route('profile.edit');
        }

        return view('admin.users.edit', compact('user'));
    }

    /**
     * Nome ed email di un altro utente. Se l'email cambia la verifica riparte, come dal Profilo:
     * ruoli e gruppi non vengono toccati.
     */
    public function update(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('manage-users');

        if ($user->is($request->user())) {
            return redirect()->route('profile.edit');
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
        ]);

        $emailChanged = strcasecmp($validated['email'], $user->email) !== 0;

        if ($emailChanged) {
            // I link di password/invito spediti al vecchio indirizzo non devono più valere
            Password::broker()->deleteToken($user);
            $user->forceFill(['email_verified_at' => null]);
        }

        $user->forceFill($validated)->save();
        Log::info('Utente modificato dallo staff', ['by' => $request->user()->id, 'user' => $user->id, 'email_changed' => $emailChanged]);

        $message = "Dati di {$user->name} aggiornati.";
        if ($emailChanged) {
            $message .= $this->sendConfirmation($user)
                ? " Mail di conferma inviata a {$user->email}."
                : ' Non è stato possibile inviare la mail di conferma: riprova con «Reinvia mail».';
        }

        return redirect()->route('admin.users.index')->with('success', $message);
    }

    /** Invia il link per scegliere una nuova password. */
    public function sendPasswordReset(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('manage-users');

        try {
            $status = Password::broker()->sendResetLink(['email' => $user->email]);
        } catch (\Throwable $e) {
            report($e);
            $status = null;
        }

        if ($status === Password::RESET_THROTTLED) {
            return back()->withErrors(['email' => 'Un link è appena stato inviato: attendi un minuto prima di riprovare.']);
        }

        if ($status !== Password::RESET_LINK_SENT) {
            return back()->withErrors(['email' => 'Non è stato possibile inviare l\'email in questo momento. Riprova più tardi.']);
        }

        Log::info('Link di reimpostazione password inviato', ['by' => $request->user()->id, 'user' => $user->id]);

        return back()->with('success', "Link per reimpostare la password inviato a {$user->email}.");
    }

    /** Nuovo token del feed ICS: il vecchio link smette subito di funzionare. */
    public function regenerateIcsToken(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('manage-users');

        $user->forceFill(['ics_token' => Str::random(64)])->save();
        Log::info('Token ICS rigenerato dallo staff', ['by' => $request->user()->id, 'user' => $user->id]);

        return back()->with('success', "Nuovo link del calendario per {$user->name}: lo trova nel suo Profilo, il precedente non funziona più.");
    }

    /** Scollega l'account Telegram di un utente. */
    public function unlinkTelegram(Request $request, User $user, TelegramLinker $linker): RedirectResponse
    {
        Gate::authorize('manage-users');

        $linker->unlink($user);
        Log::info('Telegram scollegato dallo staff', ['by' => $request->user()->id, 'user' => $user->id]);

        return back()->with('success', "Account Telegram di {$user->name} scollegato.");
    }

    /**
     * Update a user's role.
     */
    public function updateRole(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('manage-users');

        $validated = $request->validate([
            'role' => ['required', Rule::in(['Membro', 'CD', 'ADMIN'])],
        ]);

        $newRole = $validated['role'];
        $oldRoles = $user->getRoleNames()->toArray();
        $old = $oldRoles ? $oldRoles[0] : null;

        // Un utente con email non verificata non può essere promosso (chi aveva già il ruolo lo mantiene)
        if ($newRole !== 'Membro' && $newRole !== $old && ! $user->hasVerifiedEmail()) {
            return back()->withErrors(['role' => 'Solo gli utenti con email verificata possono essere CD o Admin.']);
        }

        // Prevent removing the last ADMIN
        if ($user->hasRole('ADMIN') && $newRole !== 'ADMIN' && User::role('ADMIN')->count() <= 1) {
            return back()->withErrors(['role' => 'Deve restare almeno un Admin.']);
        }

        // I mazzi di chiavi hanno sempre un proprietario del CD
        if ($newRole === 'Membro' && $user->ownedKeyBunches()->exists()) {
            return back()->withErrors(['role' => 'Questo utente possiede dei mazzi di chiavi: riassegnali prima di toglierli il ruolo.']);
        }

        $user->syncRoles([$newRole]);
        Log::info('Ruolo utente modificato', [
            'by' => $request->user()->id,
            'user' => $user->id,
            'from' => $old,
            'to' => $newRole,
        ]);

        return redirect()->route('admin.users.index')->with('success', "Ruolo aggiornato a {$newRole}.");
    }

    /**
     * Conferma a mano l'email di un utente, oppure annulla la conferma e rispedisce subito la mail.
     * Annullando, ruoli e gruppi restano (come nel cambio email dal Profilo).
     */
    public function setVerified(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('manage-users');

        $validated = $request->validate([
            'verified' => ['required', 'boolean'],
        ]);

        if ($user->is($request->user())) {
            return back()->withErrors(['verified' => 'Non puoi modificare la conferma email del tuo stesso account.']);
        }

        if ($request->boolean('verified')) {
            if (! $user->hasVerifiedEmail()) {
                $user->markEmailAsVerified();
                Log::info('Email utente confermata manualmente', ['by' => $request->user()->id, 'user' => $user->id]);
            }

            return redirect()->route('admin.users.index')->with('success', "Email di {$user->name} confermata.");
        }

        if (! $user->hasVerifiedEmail()) {
            return redirect()->route('admin.users.index')->with('success', "L'email di {$user->name} non era confermata.");
        }

        $user->forceFill(['email_verified_at' => null])->save();
        Log::info('Conferma email utente revocata', ['by' => $request->user()->id, 'user' => $user->id]);

        $message = $this->sendConfirmation($user)
            ? "Conferma email di {$user->name} annullata: nuova mail inviata a {$user->email}."
            : "Conferma email di {$user->name} annullata, ma non è stato possibile inviare la mail: riprova con «Reinvia mail».";

        return redirect()->route('admin.users.index')->with('success', $message);
    }

    /**
     * Reinvia all'utente il link di verifica dell'email.
     */
    public function resendVerification(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('manage-users');

        if ($user->hasVerifiedEmail()) {
            return back()->withErrors(['email' => 'L\'email di questo utente è già confermata.']);
        }

        if (! $this->sendConfirmation($user)) {
            return back()->withErrors(['email' => 'Non è stato possibile inviare l\'email in questo momento. Riprova più tardi.']);
        }

        return back()->with('success', "Email di conferma inviata a {$user->email}.");
    }

    /**
     * Mail che porta a confermare l'indirizzo: l'invito per chi non ha ancora scelto la password
     * (non può accedere, quindi il link di verifica non gli servirebbe), altrimenti la verifica.
     */
    private function sendConfirmation(User $user): bool
    {
        try {
            if ($user->invited_at) {
                $user->notify(new AccountInvitation(Password::broker('invites')->createToken($user)));
            } else {
                $user->sendEmailVerificationNotification();
            }
        } catch (\Throwable $e) {
            // SMTP non configurato/raggiungibile: niente 500, errore leggibile e traccia nei log.
            report($e);

            return false;
        }

        return true;
    }

    /**
     * Elimina un utente (non se possiede mazzi di chiavi: vanno prima riassegnati; quelli che aveva in prestito tornano al proprietario). Sessioni/eventi creati da lui e relativi log restano (riferimento a NULL, vedi migrazione
     * `make_user_references_nullable_on_user_delete`); le sue richieste di scambio pendenti vengono annullate;
     * appartenenze ai gruppi e ruoli spariscono con l'utente.
     */
    public function destroy(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('manage-users');

        if ($user->is($request->user())) {
            return back()->withErrors(['user' => 'Non puoi eliminare il tuo stesso account.']);
        }

        if ($user->hasRole('ADMIN') && User::role('ADMIN')->count() <= 1) {
            return back()->withErrors(['user' => 'Deve restare almeno un Admin.']);
        }

        if ($user->ownedKeyBunches()->exists()) {
            return back()->withErrors(['user' => 'Questo utente possiede dei mazzi di chiavi: riassegnali prima di eliminarlo.']);
        }

        $id = $user->id;
        $name = $user->name;

        DB::transaction(function () use ($user, $request) {
            // I mazzi che aveva in prestito tornano ai rispettivi proprietari (con una riga di storico)
            $user->heldKeyBunches()->get()->each(
                fn ($bunch) => $bunch->markReturned($request->user(), 'Il possessore è stato eliminato')
            );

            SessionSwapRequest::pending()
                ->where('requested_by', $user->id)
                ->get()
                ->each(fn (SessionSwapRequest $r) => $r->markCancelled($request->user(), 'user_deleted'));

            Password::broker()->deleteToken($user);

            $user->delete();
        });

        // Con le sessioni su database l'utente eliminato viene scollegato subito.
        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $id)->delete();
        }

        Log::warning('Utente eliminato', ['by' => $request->user()->id, 'user' => $id]);

        return redirect()->route('admin.users.index')->with('success', "Utente {$name} eliminato.");
    }
}
?>
