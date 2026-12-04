<?php

namespace App\Services\Telegram;

use RuntimeException;

/**
 * Errore restituito da Telegram (o rete non raggiungibile). Il sito non deve mai dipendere da Telegram:
 * chi invia lo cattura.
 */
class TelegramException extends RuntimeException
{
    public function __construct(
        string $message,
        public int $errorCode = 0,
        public ?int $retryAfter = null,
    ) {
        parent::__construct($message, $errorCode);
    }

    /** La destinazione (gruppo o topic) non esiste più o il bot è stato rimosso. */
    public function isTargetGone(): bool
    {
        $m = strtolower($this->getMessage());

        return str_contains($m, 'thread not found')
            || str_contains($m, 'chat not found')
            || str_contains($m, 'topic_deleted')
            || str_contains($m, 'kicked')
            || str_contains($m, 'not a member');
    }
}
