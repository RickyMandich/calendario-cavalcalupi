<?php

namespace App\Jobs;

use App\Services\Telegram\TelegramClient;
use App\Services\Telegram\TelegramException;
use App\Services\Telegram\TelegramNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Invia un messaggio Telegram: nel topic del gruppo oppure, con $privateChatId, in chat privata.
 * Se Telegram è lento o irraggiungibile si riprova con attesa crescente; se chiede di aspettare (429)
 * si rispetta `retry_after`; se il topic non esiste più si azzera l'impostazione e si avvisano i CD.
 */
class SendTelegramMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public function __construct(
        public string $text,
        public ?array $keyboard = null,
        public bool $silent = false,
        public ?int $privateChatId = null,
    ) {
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function handle(TelegramClient $client, TelegramNotifier $notifier): void
    {
        if (! $client->isConfigured()) {
            return;
        }

        $options = [];
        if ($this->keyboard) {
            $options['reply_markup'] = $this->keyboard;
        }
        if ($this->silent) {
            $options['disable_notification'] = true;
        }

        if ($this->privateChatId !== null) {
            $chatId = $this->privateChatId;
        } else {
            $target = $notifier->target();
            if (! $target) {
                $notifier->warnTopicMissing();

                return;
            }
            $chatId = $target['chat_id'];
            if ($target['thread_id'] !== null) {
                $options['message_thread_id'] = $target['thread_id'];
            }
        }

        try {
            $client->sendMessage($chatId, $this->text, $options);
        } catch (TelegramException $e) {
            if ($e->retryAfter) {
                $this->release($e->retryAfter);

                return;
            }

            if ($this->privateChatId === null && $e->isTargetGone()) {
                $notifier->forgetTarget();
                $notifier->warnTopicMissing();

                return;
            }

            // Errori del tipo 4xx (es. l'utente ha bloccato il bot) non si risolvono riprovando.
            if ($e->errorCode >= 400 && $e->errorCode < 500) {
                report($e);

                return;
            }

            throw $e;
        }
    }
}
