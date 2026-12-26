<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Scelta della password da un link ricevuto per email: reimpostazione (broker `users`, 60 minuti)
 * e invito (broker `invites`, 7 giorni, rotte con firma). Il link di reimpostazione si chiede da
 * «Password dimenticata?» o lo invia lo staff dalla pagina Utenti; l'invito lo invia solo lo staff.
 */
class PasswordResetController extends Controller
{
    /** Modulo «Password dimenticata?» della pagina di accesso. */
    public function request(): View
    {
        return view('auth.forgot-password');
    }

    /**
     * Invia il link di reimpostazione. La risposta è la stessa che l'indirizzo esista o no,
     * per non rivelare chi è iscritto.
     */
    public function email(Request $request): RedirectResponse
    {
        $validated = $request->validate(['email' => ['required', 'email']]);

        try {
            Password::broker()->sendResetLink(['email' => $validated['email']]);
        } catch (\Throwable $e) {
            report($e);
        }

        return back()->with('success', 'Se l\'indirizzo è registrato, riceverai tra poco un\'email con il link per scegliere una nuova password.');
    }

    public function show(Request $request, string $token): View
    {
        return view('auth.reset-password', [
            'invite' => false,
            'action' => route('password.update'),
            'token' => $token,
            'email' => (string) $request->query('email'),
        ]);
    }

    public function showInvite(Request $request, string $token): View
    {
        return view('auth.reset-password', [
            'invite' => true,
            'action' => $request->fullUrl(), // conserva la firma
            'token' => $token,
            'email' => (string) $request->query('email'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        return $this->apply($request, 'users', (string) $request->input('token'));
    }

    public function acceptInvite(Request $request, string $token): RedirectResponse
    {
        return $this->apply($request, 'invites', $token);
    }

    private function apply(Request $request, string $broker, string $token): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $credentials['token'] = $token;
        $credentials['password_confirmation'] = $request->input('password_confirmation');

        $status = Password::broker($broker)->reset($credentials, function (User $user, string $password) {
            // Aver ricevuto il link dimostra che l'indirizzo è suo: l'email risulta confermata
            $user->forceFill([
                'password' => $password,
                'remember_token' => Str::random(60),
                'email_verified_at' => $user->email_verified_at ?? now(),
                'invited_at' => null,
            ])->save();

            // Chi era già collegato con la vecchia password viene scollegato
            if (config('session.driver') === 'database') {
                DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
            }

            Log::info('Password impostata da link email', ['user' => $user->id]);
        });

        if ($status !== Password::PASSWORD_RESET) {
            return back()->withErrors(['email' => 'Il link non è valido o è scaduto: richiedine uno nuovo con «Password dimenticata?» nella pagina di accesso.']);
        }

        return redirect()->route($request->user() ? 'calendar.index' : 'login')
            ->with('success', 'Password impostata. Ora puoi accedere con la nuova password.');
    }
}
