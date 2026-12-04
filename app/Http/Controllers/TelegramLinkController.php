<?php

namespace App\Http\Controllers;

use App\Models\TelegramLink;
use App\Services\Telegram\LinkException;
use App\Services\Telegram\MessageFormatter;
use App\Services\Telegram\TelegramLinker;
use App\Services\Telegram\TelegramNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Collegamento dell'account Telegram dal sito: pagina del link ricevuto dal bot, avvio dal Profilo, scollegamento.
 */
class TelegramLinkController extends Controller
{
    public function __construct(private TelegramLinker $linker, private TelegramNotifier $notifier)
    {
    }

    /**
     * Pagina del link inviato dal bot (/collega). Pubblica: l'ospite può accedere o registrarsi e poi torna qui.
     */
    public function show(Request $request, string $token): View
    {
        $link = $this->linker->findUsable($token);

        if (! $link || $link->isFromSite()) {
            return view('telegram.link', ['state' => 'invalid', 'token' => $token]);
        }

        $telegramName = $link->telegram_username ? '@'.$link->telegram_username : 'id '.$link->telegram_user_id;

        if (! $request->user()) {
            // Dopo login o registrazione si torna a questa pagina (redirect()->intended()).
            $request->session()->put('url.intended', route('telegram.link.show', ['token' => $token]));

            return view('telegram.link', ['state' => 'guest', 'token' => $token, 'telegramName' => $telegramName]);
        }

        return view('telegram.link', [
            'state' => 'confirm',
            'token' => $token,
            'telegramName' => $telegramName,
            'user' => $request->user(),
        ]);
    }

    public function confirm(Request $request, string $token): RedirectResponse
    {
        $link = $this->linker->findUsable($token);
        if (! $link) {
            return redirect()->route('telegram.link.show', ['token' => $token]);
        }

        try {
            $telegramLink = $this->linker->completeFromBrowser($link, $request->user());
        } catch (LinkException $e) {
            return redirect()->route('telegram.link.show', ['token' => $token])->withErrors(['telegram' => $e->getMessage()]);
        }

        $this->notifier->sendPrivate($telegramLink->telegram_user_id, [
            'text' => '✅ Collegato come <b>'.MessageFormatter::e($request->user()->name).'</b>. Scrivi /aiuto per vedere cosa puoi fare.',
        ]);

        return redirect()->route('profile.edit')->with('success', 'Account Telegram collegato.');
    }

    /** Profilo → «Collega Telegram»: apre il bot con il token, basta premere «Avvia». */
    public function start(Request $request): RedirectResponse
    {
        $bot = config('services.telegram.bot_username');
        if (blank($bot)) {
            return back()->withErrors(['telegram' => 'Il bot Telegram non è ancora configurato.']);
        }

        $user = $request->user();
        if ($user->telegramLink) {
            return back()->withErrors(['telegram' => 'Il tuo account è già collegato a Telegram.']);
        }

        $raw = $this->linker->createSiteToken($user);

        return redirect()->away('https://t.me/'.ltrim($bot, '@').'?start=link_'.$raw);
    }

    /** Dove ricevere le notifiche personali (cambio giorno eseguito, scambio confermato): email, Telegram o entrambe. */
    public function updateChannel(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'notification_channel' => ['required', Rule::in(array_keys(TelegramLink::CHANNELS))],
        ]);

        $link = $request->user()->telegramLink;
        if (! $link) {
            return back()->withErrors(['telegram' => 'Collega prima il tuo account Telegram.']);
        }

        $link->update($validated);

        return back()->with('success', 'Preferenza delle notifiche salvata.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $this->linker->unlink($request->user());

        return back()->with('success', 'Account Telegram scollegato.');
    }
}
