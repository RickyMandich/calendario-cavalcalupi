<?php

namespace App\Telegram\Commands;

use App\Models\TelegramSetting;
use App\Services\Telegram\TelegramClient;
use App\Services\Telegram\TelegramException;
use App\Telegram\Context;
use Illuminate\Support\Facades\Cache;

/**
 * /imposta_topic, da scrivere DENTRO il topic «presenza» del gruppo. Telegram non permette ai bot di elencare i topic:
 * il bot risponde nel topic con un pulsante e, quando viene premuto, ricorda gruppo e topic.
 * Serve essere CD/Admin sul sito (account collegato) E amministratore del gruppo Telegram, sia per il comando
 * sia per il pulsante (che in un gruppo può premere chiunque).
 */
class SetTopicCommand
{
    public function __construct(private TelegramClient $client)
    {
    }

    public function handle(Context $ctx, string $args = ''): void
    {
        if ($error = $this->denial($ctx)) {
            $ctx->reply($error);

            return;
        }

        $ctx->reply('Vuoi usare <b>questo topic</b> per le comunicazioni del calendario (sessioni create, annullate, spostate)?', [
            'reply_markup' => ['inline_keyboard' => [[
                ['text' => 'Usa questo topic per le notifiche', 'callback_data' => 'topic:set'],
            ]]],
        ]);
    }

    /** Pressione del pulsante: si ricontrolla chi l'ha premuto, poi si salvano gruppo e topic. */
    public function confirm(Context $ctx): void
    {
        if ($error = $this->denial($ctx)) {
            $ctx->answer($error, true);

            return;
        }

        TelegramSetting::put(TelegramSetting::GROUP_CHAT, (string) $ctx->chatId);
        TelegramSetting::put(TelegramSetting::TOPIC, $ctx->threadId !== null ? (string) $ctx->threadId : '');
        Cache::forget('telegram:topic-warning');

        $ctx->answer('Fatto!');
        $ctx->edit('✅ <b>Topic impostato.</b> Da ora le comunicazioni sul calendario arrivano qui.');
    }

    /** Motivo per cui chi scrive non può impostare il topic, o null se può. */
    private function denial(Context $ctx): ?string
    {
        if ($ctx->anonymous || ! $ctx->fromId) {
            return 'Scrivi dal tuo account personale: gli amministratori anonimi non si possono riconoscere.';
        }
        if (! $ctx->user) {
            return 'Prima collega il tuo account: scrivimi /collega in chat privata.';
        }
        if (! $ctx->user->isStaff()) {
            return 'Serve essere CD o Admin sul sito.';
        }

        try {
            $status = $this->client->getChatMemberStatus($ctx->chatId, $ctx->fromId);
        } catch (TelegramException) {
            return 'Non riesco a verificare se sei amministratore del gruppo: riprova tra poco.';
        }

        if (! in_array($status, ['creator', 'administrator'], true)) {
            return 'Serve essere amministratore del gruppo Telegram.';
        }

        return null;
    }
}
