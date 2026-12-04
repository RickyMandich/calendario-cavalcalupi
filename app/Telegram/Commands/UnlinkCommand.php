<?php

namespace App\Telegram\Commands;

use App\Services\Telegram\TelegramLinker;
use App\Telegram\Context;

/**
 * /scollega: chiede conferma con due pulsanti, poi toglie il collegamento (l'account del sito resta com'è).
 */
class UnlinkCommand
{
    public function __construct(private TelegramLinker $linker)
    {
    }

    public function handle(Context $ctx, string $args = ''): void
    {
        $ctx->reply('Vuoi scollegare questo Telegram dal tuo account del sito? Dopo non potrai più dare ordini dal bot finché non ricolleghi.', [
            'reply_markup' => ['inline_keyboard' => [[
                ['text' => 'Sì, scollega', 'callback_data' => 'unlink:yes'],
                ['text' => 'Annulla', 'callback_data' => 'unlink:no'],
            ]]],
        ]);
    }

    /** Risposta ai pulsanti di conferma. */
    public function choose(Context $ctx, bool $confirmed): void
    {
        if (! $ctx->isPrivate() || ! $ctx->user) {
            $ctx->answer();

            return;
        }

        if ($confirmed) {
            $this->linker->unlink($ctx->user);
            $ctx->answer('Scollegato');
            $ctx->edit('✅ Account scollegato. Per ricollegarti scrivi /collega.');

            return;
        }

        $ctx->answer();
        $ctx->edit('Ok, resti collegato.');
    }
}
