<?php

namespace App\Services\Telegram;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Client minimale per le Bot API di Telegram (solo i metodi che servono), basato sull'`Http` di Laravel.
 * Nei test si simula con `Http::fake(['api.telegram.org/*' => ...])`.
 */
class TelegramClient
{
    public function isConfigured(): bool
    {
        return filled(config('services.telegram.token'));
    }

    /**
     * @return mixed il campo `result` della risposta
     *
     * @throws TelegramException
     */
    public function call(string $method, array $params = [], int $timeout = 10): mixed
    {
        $token = config('services.telegram.token');
        if (blank($token)) {
            throw new TelegramException('Bot Telegram non configurato (TELEGRAM_BOT_TOKEN mancante).');
        }

        try {
            $response = Http::timeout($timeout)->asJson()->post("https://api.telegram.org/bot{$token}/{$method}", $params);
        } catch (ConnectionException $e) {
            throw new TelegramException('Telegram non raggiungibile: '.$e->getMessage());
        }

        $json = $response->json();
        if (! is_array($json) || ! ($json['ok'] ?? false)) {
            throw new TelegramException(
                (string) ($json['description'] ?? 'Errore Telegram'),
                (int) ($json['error_code'] ?? $response->status()),
                isset($json['parameters']['retry_after']) ? (int) $json['parameters']['retry_after'] : null,
            );
        }

        return $json['result'] ?? null;
    }

    /**
     * Messaggio in HTML. $options: reply_markup, message_thread_id, disable_notification...
     */
    public function sendMessage(int|string $chatId, string $text, array $options = []): mixed
    {
        return $this->call('sendMessage', array_merge([
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
        ], $options));
    }

    public function editMessageText(int|string $chatId, int $messageId, string $text, array $options = []): mixed
    {
        return $this->call('editMessageText', array_merge([
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
        ], $options));
    }

    public function answerCallbackQuery(string $callbackQueryId, ?string $text = null, bool $alert = false): mixed
    {
        return $this->call('answerCallbackQuery', array_filter([
            'callback_query_id' => $callbackQueryId,
            'text' => $text,
            'show_alert' => $alert ?: null,
        ], fn ($v) => $v !== null));
    }

    /** Stato di un utente in una chat: creator, administrator, member, restricted, left, kicked. */
    public function getChatMemberStatus(int|string $chatId, int $userId): string
    {
        $member = $this->call('getChatMember', ['chat_id' => $chatId, 'user_id' => $userId]);

        return (string) ($member['status'] ?? 'left');
    }

    public function leaveChat(int|string $chatId): mixed
    {
        return $this->call('leaveChat', ['chat_id' => $chatId]);
    }

    public function setWebhook(string $url, string $secret, array $allowedUpdates): mixed
    {
        return $this->call('setWebhook', [
            'url' => $url,
            'secret_token' => $secret,
            'allowed_updates' => $allowedUpdates,
            'drop_pending_updates' => false,
        ]);
    }

    public function deleteWebhook(): mixed
    {
        return $this->call('deleteWebhook');
    }

    public function getWebhookInfo(): mixed
    {
        return $this->call('getWebhookInfo');
    }

    public function getUpdates(int $offset, int $timeout = 25): array
    {
        return (array) $this->call('getUpdates', [
            'offset' => $offset,
            'timeout' => $timeout,
            'allowed_updates' => ['message', 'callback_query', 'my_chat_member'],
        ], $timeout + 10);
    }
}
