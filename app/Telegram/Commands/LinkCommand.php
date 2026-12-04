<?php

namespace App\Telegram\Commands;

use App\Services\Telegram\MessageFormatter;
use App\Services\Telegram\TelegramLinker;
use App\Models\TelegramLinkToken;
use App\Telegram\Context;

/**
 * /collega: manda un link personale monouso da aprire nel browser (login o registrazione se serve).
 */
class LinkCommand
{
    public function __construct(private TelegramLinker $linker)
    {
    }

    public function handle(Context $ctx, string $args = ''): void
    {
        if ($ctx->user) {
            $name = MessageFormatter::e($ctx->user->name);
            $ctx->reply("Sei già collegato come <b>{$name}</b>. Per cambiare account scrivi prima /scollega.");

            return;
        }

        $raw = $this->linker->createBotToken($ctx->fromId, $ctx->fromUsername);
        $url = route('telegram.link.show', ['token' => $raw]);

        $text = "Apri questo link entro ".TelegramLinkToken::TTL_MINUTES." minuti per collegare il tuo account del sito:\n".MessageFormatter::e($url)
            ."\n\nSe non sei ancora iscritto al sito, nella pagina puoi registrarti. Il link vale una sola volta e non condividerlo con nessuno.";

        $options = [];
        if ($keyboard = MessageFormatter::keyboard([MessageFormatter::button('Collega il mio account', $url)])) {
            $options['reply_markup'] = $keyboard;
        }

        $ctx->reply($text, $options);
    }
}
