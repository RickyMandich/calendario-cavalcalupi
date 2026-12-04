<?php

namespace App\Telegram;

use App\Models\User;
use App\Services\Telegram\TelegramClient;
use App\Services\Telegram\TelegramException;

/**
 * Un messaggio o la pressione di un pulsante, già "ripulito" e con gli strumenti per rispondere.
 * `user` è l'utente del sito collegato a chi scrive (null se non collegato): ogni azione deve passare
 * dai Gate di quell'utente, mai da privilegi del bot.
 */
class Context
{
    /** Id con cui Telegram firma i messaggi degli amministratori anonimi di un gruppo. */
    private const ANONYMOUS_ADMIN_ID = 1087968824;

    public ?User $user = null;

    public function __construct(
        public readonly TelegramClient $client,
        public readonly string $kind,
        public readonly int $chatId,
        public readonly string $chatType,
        public readonly ?int $threadId,
        public readonly ?int $fromId,
        public readonly ?string $fromUsername,
        public readonly bool $anonymous,
        public readonly string $text,
        public readonly ?string $callbackId = null,
        public readonly ?string $data = null,
        public readonly ?int $messageId = null,
    ) {
    }

    /**
     * @param  array  $update  payload di Telegram
     * @return self|null null se non è un messaggio/callback da gestire (canali, bot, altro)
     */
    public static function fromUpdate(array $update, TelegramClient $client): ?self
    {
        $callback = $update['callback_query'] ?? null;
        $message = $callback['message'] ?? $update['message'] ?? null;
        if (! is_array($message)) {
            return null;
        }

        $chat = $message['chat'] ?? null;
        $type = $chat['type'] ?? null;
        if (! isset($chat['id']) || ! in_array($type, ['private', 'group', 'supergroup'], true)) {
            return null;
        }

        $from = $callback['from'] ?? $message['from'] ?? null;
        if (($from['is_bot'] ?? false) === true) {
            return null;
        }

        $fromId = isset($from['id']) ? (int) $from['id'] : null;
        $anonymous = isset($message['sender_chat']) || $fromId === self::ANONYMOUS_ADMIN_ID;

        // message_thread_id vale come topic solo se il messaggio è davvero di un topic (non una semplice risposta).
        $thread = ($message['is_topic_message'] ?? false) && isset($message['message_thread_id'])
            ? (int) $message['message_thread_id']
            : null;

        return new self(
            client: $client,
            kind: $callback ? 'callback' : 'message',
            chatId: (int) $chat['id'],
            chatType: $type,
            threadId: $thread,
            fromId: $fromId,
            fromUsername: $from['username'] ?? null,
            anonymous: $anonymous,
            text: $callback ? '' : trim((string) ($message['text'] ?? '')),
            callbackId: $callback['id'] ?? null,
            data: $callback['data'] ?? null,
            messageId: isset($message['message_id']) ? (int) $message['message_id'] : null,
        );
    }

    public function isPrivate(): bool
    {
        return $this->chatType === 'private';
    }

    public function isGroup(): bool
    {
        return ! $this->isPrivate();
    }

    /** Risponde nella stessa chat (e nello stesso topic, se è un gruppo con topic). Non lancia mai eccezioni. */
    public function reply(string $text, array $options = []): void
    {
        if ($this->isGroup() && $this->threadId !== null && ! isset($options['message_thread_id'])) {
            $options['message_thread_id'] = $this->threadId;
        }

        try {
            $this->client->sendMessage($this->chatId, $text, $options);
        } catch (TelegramException $e) {
            report($e);
        }
    }

    /** @param  list<string>  $texts */
    public function replyMany(array $texts): void
    {
        foreach ($texts as $text) {
            $this->reply($text);
        }
    }

    /** Conferma la pressione di un pulsante (toglie l'animazione di attesa), con un avviso opzionale. */
    public function answer(?string $text = null, bool $alert = false): void
    {
        if ($this->callbackId === null) {
            return;
        }

        try {
            $this->client->answerCallbackQuery($this->callbackId, $text, $alert);
        } catch (TelegramException $e) {
            report($e);
        }
    }

    /** Modifica il messaggio del pulsante premuto; senza $keyboard i pulsanti spariscono. */
    public function edit(string $text, ?array $keyboard = null): void
    {
        if ($this->messageId === null) {
            return;
        }

        try {
            $this->client->editMessageText($this->chatId, $this->messageId, $text, [
                'reply_markup' => $keyboard ?? ['inline_keyboard' => []],
            ]);
        } catch (TelegramException $e) {
            report($e);
        }
    }
}
