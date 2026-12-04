<?php

namespace App\Services\Telegram;

use RuntimeException;

/**
 * Collegamento account non possibile (conflitto con un altro collegamento). Il messaggio è in italiano
 * e pronto da mostrare all'utente, sul sito o in chat.
 */
class LinkException extends RuntimeException
{
}
