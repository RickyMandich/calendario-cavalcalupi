<?php

namespace App\Telegram\Commands;

use App\Services\Telegram\LinkException;
use App\Services\Telegram\MessageFormatter;
use App\Services\Telegram\TelegramLinker;
use App\Telegram\Context;
use App\Telegram\Flows\NewSessionFlow;
use App\Telegram\Flows\OfferSwapFlow;

/**
 * /start. Con il parametro `link_<token>` (arriva dal Profilo del sito) completa il collegamento dell'account.
 */
class StartCommand
{
    public function __construct(private TelegramLinker $linker)
    {
    }

    public function handle(Context $ctx, string $args = ''): void
    {
        if (str_starts_with($args, 'link_')) {
            $this->completeLink($ctx, substr($args, 5));

            return;
        }

        if (str_starts_with($args, 'swap_') || str_starts_with($args, 'new_')) {
            $this->deepLink($ctx, $args);

            return;
        }

        if ($ctx->user) {
            $ctx->reply('Ciao <b>'.MessageFormatter::e($ctx->user->name).'</b>! Sei collegato al calendario Cavalcalupi. Scrivi /aiuto per l\'elenco dei comandi.');

            return;
        }

        $ctx->reply("Ciao! Sono il bot del calendario Cavalcalupi.\n\nCon /settimana vedi le sessioni della settimana. Per fare operazioni sul calendario devi prima collegare il tuo account del sito: scrivi /collega.");
    }

    /**
     * Pulsanti sotto i messaggi del gruppo: `swap_<id>` = «Offri scambio», `new_<data>` = «Proponi una sessione per questo giorno».
     */
    private function deepLink(Context $ctx, string $args): void
    {
        if (! $ctx->user) {
            $ctx->reply('Per continuare collega prima il tuo account: scrivi /collega, poi premi di nuovo il pulsante nel gruppo.');

            return;
        }

        if (str_starts_with($args, 'swap_')) {
            app(OfferSwapFlow::class)->start($ctx, (int) substr($args, 5));

            return;
        }

        app(NewSessionFlow::class)->start($ctx, substr($args, 4));
    }

    private function completeLink(Context $ctx, string $raw): void
    {
        $token = $this->linker->findUsable($raw);
        if (! $token || ! $token->isFromSite()) {
            $ctx->reply('Questo link non è valido o è scaduto. Generane uno nuovo dal tuo Profilo sul sito.');

            return;
        }

        try {
            $link = $this->linker->completeFromBot($token, $ctx->fromId, $ctx->fromUsername);
        } catch (LinkException $e) {
            $ctx->reply(MessageFormatter::e($e->getMessage()));

            return;
        }

        $ctx->reply('✅ Collegato come <b>'.MessageFormatter::e($link->user->name).'</b>. Scrivi /aiuto per vedere cosa puoi fare.');
    }
}
