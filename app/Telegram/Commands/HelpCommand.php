<?php

namespace App\Telegram\Commands;

use App\Services\Telegram\MessageFormatter;
use App\Telegram\BotHandler;
use App\Telegram\Context;

/**
 * /aiuto: elenca i comandi disponibili nel contesto (chat privata o gruppo), leggendoli da BotHandler::COMMANDS.
 */
class HelpCommand
{
    public function handle(Context $ctx, string $args = ''): void
    {
        $lines = ['<b>Comandi</b>'];

        foreach (BotHandler::COMMANDS as $name => $definition) {
            if ($definition['help'] === null) {
                continue;
            }
            if (! in_array($definition['scope'], ['both', $ctx->isPrivate() ? 'private' : 'group'], true)) {
                continue;
            }
            $lines[] = '/'.$name.' — '.MessageFormatter::e($definition['help']);
        }

        if ($ctx->isPrivate() && ! $ctx->user) {
            $lines[] = '';
            $lines[] = 'Per operare sul calendario collega il tuo account con /collega.';
        }

        $ctx->reply(implode("\n", $lines));
    }
}
