<?php

namespace App\Services\Telegram;

use App\Models\TelegramLink;
use App\Models\TelegramLinkToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Collegamento account del sito <-> account Telegram.
 *  - dal bot:  /collega crea un token legato all'utente Telegram; l'utente lo apre nel browser (login/registrazione
 *              se serve) e conferma → completeFromBrowser()
 *  - dal sito: Profilo → «Collega Telegram» crea un token legato all'utente del sito; il bot lo riceve con
 *              /start link_<token> → completeFromBot()
 * I token sono casuali, monouso, scadono in pochi minuti e si salvano solo come hash.
 */
class TelegramLinker
{
    public function userFor(int $telegramUserId): ?User
    {
        return TelegramLink::with('user')->where('telegram_user_id', $telegramUserId)->first()?->user;
    }

    /** @return string token in chiaro (da mettere nel link; non viene salvato) */
    public function createBotToken(int $telegramUserId, ?string $username): string
    {
        TelegramLinkToken::whereNull('used_at')->where('telegram_user_id', $telegramUserId)->whereNull('user_id')->delete();

        return $this->store([
            'telegram_user_id' => $telegramUserId,
            'telegram_username' => $username,
        ]);
    }

    /** @return string token in chiaro (da mettere nel link; non viene salvato) */
    public function createSiteToken(User $user): string
    {
        TelegramLinkToken::whereNull('used_at')->where('user_id', $user->id)->delete();

        return $this->store(['user_id' => $user->id]);
    }

    /** Token valido (esistente, non usato, non scaduto) dato il valore in chiaro. */
    public function findUsable(string $raw): ?TelegramLinkToken
    {
        if ($raw === '' || strlen($raw) > 128) {
            return null;
        }

        return TelegramLinkToken::usable()->where('token_hash', TelegramLinkToken::hash($raw))->first();
    }

    /**
     * L'utente del sito conferma dal browser un token nato dal bot.
     *
     * @throws LinkException
     */
    public function completeFromBrowser(TelegramLinkToken $token, User $user): TelegramLink
    {
        return DB::transaction(function () use ($token, $user) {
            $fresh = TelegramLinkToken::usable()->whereKey($token->id)->lockForUpdate()->first();
            if (! $fresh || $fresh->isFromSite() || $fresh->telegram_user_id === null) {
                throw new LinkException('Il link non è valido o è scaduto. Scrivi /collega al bot per averne uno nuovo.');
            }

            $link = $this->bind($user, $fresh->telegram_user_id, $fresh->telegram_username);
            $fresh->markUsed();

            return $link;
        });
    }

    /**
     * Il bot riceve /start link_<token> da un utente Telegram: collega al token nato dal sito.
     *
     * @throws LinkException
     */
    public function completeFromBot(TelegramLinkToken $token, int $telegramUserId, ?string $username): TelegramLink
    {
        return DB::transaction(function () use ($token, $telegramUserId, $username) {
            $fresh = TelegramLinkToken::usable()->whereKey($token->id)->lockForUpdate()->first();
            if (! $fresh || ! $fresh->isFromSite()) {
                throw new LinkException('Il link non è valido o è scaduto. Generane uno nuovo dal tuo Profilo sul sito.');
            }

            $user = User::find($fresh->user_id);
            if (! $user) {
                throw new LinkException('L\'account del sito non esiste più.');
            }

            $link = $this->bind($user, $telegramUserId, $username);
            $fresh->markUsed();

            return $link;
        });
    }

    public function unlink(User $user): void
    {
        TelegramLink::where('user_id', $user->id)->delete();
    }

    /**
     * Un account Telegram corrisponde a un solo account del sito e viceversa.
     *
     * @throws LinkException
     */
    private function bind(User $user, int $telegramUserId, ?string $username): TelegramLink
    {
        $byUser = TelegramLink::where('user_id', $user->id)->first();
        $byTelegram = TelegramLink::where('telegram_user_id', $telegramUserId)->first();

        if ($byUser && $byTelegram && $byUser->id === $byTelegram->id) {
            return $byUser; // già collegati tra loro: operazione idempotente
        }
        if ($byUser) {
            throw new LinkException("Questo account del sito è già collegato a un altro Telegram ({$byUser->displayName()}). Scollegalo prima dal Profilo.");
        }
        if ($byTelegram) {
            throw new LinkException('Questo Telegram è già collegato a un altro account del sito. Scrivi /scollega al bot per scollegarlo, poi riprova.');
        }

        return TelegramLink::create([
            'user_id' => $user->id,
            'telegram_user_id' => $telegramUserId,
            'telegram_username' => $username,
        ]);
    }

    private function store(array $attributes): string
    {
        $raw = Str::random(40);

        TelegramLinkToken::create($attributes + [
            'token_hash' => TelegramLinkToken::hash($raw),
            'expires_at' => now()->addMinutes(TelegramLinkToken::TTL_MINUTES),
        ]);

        return $raw;
    }
}
