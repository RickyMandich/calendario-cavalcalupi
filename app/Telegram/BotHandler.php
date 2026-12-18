<?php

namespace App\Telegram;

use App\Models\TelegramConversation;
use App\Models\TelegramSetting;
use App\Services\Telegram\TelegramClient;
use App\Services\Telegram\TelegramException;
use App\Services\Telegram\TelegramLinker;
use App\Telegram\Commands\HelpCommand;
use App\Telegram\Commands\LinkCommand;
use App\Telegram\Commands\ProfileCommand;
use App\Telegram\Commands\SetTopicCommand;
use App\Telegram\Commands\StartCommand;
use App\Telegram\Commands\UnlinkCommand;
use App\Telegram\Commands\WeekCommand;
use App\Telegram\Flows\CancelSessionFlow;
use App\Telegram\Flows\EditSessionFlow;
use App\Telegram\Flows\MoveSessionFlow;
use App\Telegram\Flows\NewAssemblyFlow;
use App\Telegram\Flows\NewAssociationEventFlow;
use App\Telegram\Flows\NewSessionFlow;
use App\Telegram\Flows\OfferSwapFlow;
use App\Telegram\Flows\RequestsCommand;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Smista gli aggiornamenti di Telegram (webhook o polling) ai comandi.
 *
 * Regole generali:
 *  - gli «ordini» si danno solo in chat privata, da un account collegato; nel gruppo il bot scrive le
 *    comunicazioni e risponde solo a /settimana (nel topic collegato) e /imposta_topic;
 *  - il bot lavora in un solo gruppo: gli altri vengono abbandonati e ignorati;
 *  - mentre un comando è in esecuzione l'utente collegato è anche l'utente autenticato dell'app, così lo storico
 *    modifiche (EventObserver usa Auth::id()) attribuisce l'azione a lui.
 */
class BotHandler
{
    /**
     * Comandi disponibili. scope: private | group | both. link: richiede un account collegato.
     * help: descrizione mostrata da /aiuto (null = non elencato).
     */
    public const COMMANDS = [
        'start' => ['class' => StartCommand::class, 'scope' => 'private', 'link' => false, 'help' => null],
        'aiuto' => ['class' => HelpCommand::class, 'scope' => 'both', 'link' => false, 'help' => 'Elenco dei comandi'],
        'collega' => ['class' => LinkCommand::class, 'scope' => 'private', 'link' => false, 'help' => 'Collega il tuo account del sito'],
        'scollega' => ['class' => UnlinkCommand::class, 'scope' => 'private', 'link' => true, 'help' => 'Scollega il tuo account'],
        'nuova' => ['class' => NewSessionFlow::class, 'scope' => 'private', 'link' => true, 'help' => 'Crea una sessione'],
        'sposta' => ['class' => MoveSessionFlow::class, 'scope' => 'private', 'link' => true, 'help' => 'Cambia giorno a una sessione'],
        'annulla' => ['class' => CancelSessionFlow::class, 'scope' => 'private', 'link' => true, 'help' => 'Annulla una sessione (CD/Admin: anche assemblee ed eventi)'],
        'modifica' => ['class' => EditSessionFlow::class, 'scope' => 'private', 'link' => true, 'help' => 'Cambia titolo o descrizione di una sessione (CD/Admin: anche assemblee ed eventi)'],
        'richieste' => ['class' => RequestsCommand::class, 'scope' => 'private', 'link' => true, 'help' => 'Richieste di cambio giorno in attesa'],
        'assemblea' => ['class' => NewAssemblyFlow::class, 'scope' => 'private', 'link' => true, 'help' => 'Crea un\'assemblea (CD/Admin)'],
        'evento' => ['class' => NewAssociationEventFlow::class, 'scope' => 'private', 'link' => true, 'help' => 'Crea un evento associativo (CD/Admin)'],
        'profilo' => ['class' => ProfileCommand::class, 'scope' => 'private', 'link' => true, 'help' => 'Apri nel browser il profilo e le altre pagine del sito'],
        'settimana' => ['class' => WeekCommand::class, 'scope' => 'both', 'link' => false, 'help' => 'Sessioni della settimana corrente'],
        'imposta_topic' => ['class' => SetTopicCommand::class, 'scope' => 'group', 'link' => false, 'help' => 'Imposta il topic delle notifiche (CD/Admin e amministratori del gruppo)'],
    ];

    private const ALIASES = ['help' => 'aiuto'];

    /**
     * Comandi a passi, per codice di callback_data («n:g:12» = flusso «n», azione «g», argomento «12»).
     * Il codice di ogni classe (`code()`) deve coincidere con la chiave.
     */
    private const FLOWS = [
        'n' => NewSessionFlow::class,
        's' => MoveSessionFlow::class,
        'a' => CancelSessionFlow::class,
        'm' => EditSessionFlow::class,
        'o' => OfferSwapFlow::class,
        'r' => RequestsCommand::class,
        'e' => NewAssemblyFlow::class,
        'v' => NewAssociationEventFlow::class,
    ];

    public function __construct(
        private TelegramClient $client,
        private TelegramLinker $linker,
    ) {
    }

    public function handle(array $update): void
    {
        if (isset($update['my_chat_member'])) {
            $this->handleMembership($update['my_chat_member']);

            return;
        }

        $ctx = Context::fromUpdate($update, $this->client);
        if (! $ctx) {
            return;
        }

        if ($ctx->isGroup() && ! $this->groupAllowed($ctx->chatId)) {
            return;
        }

        $ctx->user = $ctx->fromId ? $this->linker->userFor($ctx->fromId) : null;

        $previous = Auth::hasUser() ? Auth::user() : null;
        if ($ctx->user) {
            Auth::setUser($ctx->user);
        }

        try {
            $ctx->kind === 'callback' ? $this->handleCallback($ctx) : $this->handleMessage($ctx);
        } finally {
            $previous ? Auth::setUser($previous) : Auth::forgetUser();
        }
    }

    private function handleMessage(Context $ctx): void
    {
        if (! str_starts_with($ctx->text, '/')) {
            if ($ctx->isPrivate() && $ctx->text !== '') {
                $this->handleText($ctx);
            }

            return;
        }

        if (! preg_match('#^/([A-Za-z0-9_]+)(?:@([A-Za-z0-9_]+))?(?:\s+(.*))?$#su', $ctx->text, $m)) {
            return;
        }

        // Comando indirizzato a un altro bot presente nel gruppo (/cmd@altro_bot): non è per noi.
        $botName = config('services.telegram.bot_username');
        if (! empty($m[2]) && filled($botName) && strcasecmp($m[2], $botName) !== 0) {
            // Si scrive nel log: con TELEGRAM_BOT_USERNAME sbagliato il bot sembrerebbe muto senza motivo.
            Log::info('Telegram: comando ignorato perché indirizzato a un altro bot.', [
                'command' => $m[1],
                'addressed_to' => $m[2],
                'configured_username' => $botName,
            ]);

            return;
        }

        $name = strtolower($m[1]);
        $name = self::ALIASES[$name] ?? $name;
        $definition = self::COMMANDS[$name] ?? null;

        if (! $definition) {
            if ($ctx->isPrivate()) {
                $ctx->reply('Comando non riconosciuto. Scrivi /aiuto per l\'elenco dei comandi.');
            }

            return;
        }

        if ($definition['scope'] === 'private' && ! $ctx->isPrivate()) {
            $ctx->reply('Questo comando funziona solo in chat privata con il bot.');

            return;
        }
        if ($definition['scope'] === 'group' && $ctx->isPrivate()) {
            $ctx->reply('Questo comando va usato dentro il topic del gruppo.');

            return;
        }
        if ($definition['link'] && ! $ctx->user) {
            $ctx->reply('Per usare questo comando collega prima il tuo account: scrivi /collega.');

            return;
        }

        app($definition['class'])->handle($ctx, trim($m[3] ?? ''));
    }

    private function handleCallback(Context $ctx): void
    {
        match ($ctx->data) {
            'topic:set' => $ctx->isGroup() ? app(SetTopicCommand::class)->confirm($ctx) : $ctx->answer(),
            'unlink:yes' => app(UnlinkCommand::class)->choose($ctx, true),
            'unlink:no' => app(UnlinkCommand::class)->choose($ctx, false),
            default => $this->handleFlowCallback($ctx),
        };
    }

    /** Testo libero in privato: se c'è un flusso in corso (es. il titolo di /nuova) lo riceve lui. */
    private function handleText(Context $ctx): void
    {
        $conversation = $ctx->user ? TelegramConversation::current($ctx->fromId) : null;
        $flow = $conversation ? (self::FLOWS[$conversation->flow] ?? null) : null;

        if ($flow) {
            app($flow)->text($ctx, $conversation);

            return;
        }

        $ctx->reply('Non ho capito. Scrivi /aiuto per l\'elenco dei comandi.');
    }

    /** Pulsante di un flusso: «codice:azione[:argomento]». Serve un account collegato. */
    private function handleFlowCallback(Context $ctx): void
    {
        [$code, $action, $arg] = array_pad(explode(':', (string) $ctx->data, 3), 3, null);
        $flow = self::FLOWS[$code] ?? null;

        if (! $flow || $action === null || ! $ctx->isPrivate()) {
            $ctx->answer();

            return;
        }

        if (! $ctx->user) {
            $ctx->answer('Collega prima il tuo account: scrivi /collega.', true);

            return;
        }

        app($flow)->callback($ctx, $action, $arg);
    }

    /**
     * Il bot lavora in un solo gruppo: se ne è già configurato uno diverso da $chatId, lo abbandona.
     * Finché nessun gruppo è configurato, qualunque gruppo può ricevere /imposta_topic (che richiede comunque
     * CD/Admin collegato e amministratore del gruppo).
     */
    private function groupAllowed(int $chatId): bool
    {
        $configured = TelegramSetting::get(TelegramSetting::GROUP_CHAT);
        if ($configured === null || $configured === (string) $chatId) {
            return true;
        }

        $this->leave($chatId);

        return false;
    }

    /** Il bot è stato aggiunto a una chat: se è un gruppo diverso da quello configurato, esce subito. */
    private function handleMembership(array $change): void
    {
        $chat = $change['chat'] ?? [];
        $status = $change['new_chat_member']['status'] ?? null;

        if (in_array($chat['type'] ?? null, ['group', 'supergroup'], true)
            && in_array($status, ['member', 'administrator'], true)
            && isset($chat['id'])) {
            $this->groupAllowed((int) $chat['id']);
        }
    }

    private function leave(int $chatId): void
    {
        try {
            $this->client->leaveChat($chatId);
        } catch (TelegramException $e) {
            report($e);
        }
    }
}
