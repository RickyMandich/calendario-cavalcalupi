<?php

namespace App\Telegram\Commands;

use App\Services\Telegram\TelegramNotifier;
use App\Services\Telegram\WeekSchedule;
use App\Telegram\Context;
use Illuminate\Support\Facades\Log;

/**
 * /settimana: sessioni, assemblee ed eventi della settimana corrente (lunedì-domenica).
 *  - nel gruppo risponde solo nel topic collegato e mostra sempre tutto (il calendario è pubblico);
 *  - in privato `/settimana mie` filtra sui gruppi dell'utente collegato.
 */
class WeekCommand
{
    public function __construct(private TelegramNotifier $notifier, private WeekSchedule $week)
    {
    }

    public function handle(Context $ctx, string $args = ''): void
    {
        if ($ctx->isGroup() && ! $this->inLinkedTopic($ctx)) {
            // Nel gruppo si tace di proposito; il log serve a capire perché.
            Log::info('Telegram: /settimana ignorato fuori dal topic collegato.', [
                'chat_id' => $ctx->chatId,
                'thread_id' => $ctx->threadId,
                'target' => $this->notifier->target(),
            ]);

            return;
        }

        $mine = $ctx->isPrivate() && in_array(mb_strtolower($args), ['mie', 'miei', 'mio'], true);
        if ($mine && ! $ctx->user) {
            $ctx->reply('Per filtrare sui tuoi gruppi collega prima il tuo account: scrivi /collega.');

            return;
        }

        $ctx->replyMany($this->week->messages($mine ? $ctx->user : null));
    }

    private function inLinkedTopic(Context $ctx): bool
    {
        $target = $this->notifier->target();

        return $target !== null
            && (string) $ctx->chatId === $target['chat_id']
            && $ctx->threadId === $target['thread_id'];
    }
}
