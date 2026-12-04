<?php

namespace Tests\Concerns;

use App\Models\TelegramLink;
use App\Models\TelegramSetting;
use App\Models\User;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * Helper per i test del bot Telegram: configurazione, finto Telegram (Http::fake), payload di esempio del webhook.
 */
trait FakesTelegram
{
    protected int $telegramUpdateId = 1000;

    /** Configura il bot (token, username, segreto) e simula le risposte di Telegram. */
    protected function enableTelegram(array $overrides = []): void
    {
        config([
            'services.telegram.token' => 'TESTTOKEN',
            'services.telegram.bot_username' => 'cavalcalupi_bot',
            'services.telegram.webhook_secret' => 'test-secret',
        ]);

        $this->fakeTelegram($overrides);
    }

    /**
     * Parte sempre da un client HTTP nuovo: Http::fake() richiamato una seconda volta non azzera le chiamate
     * registrate e le risposte già definite hanno la precedenza su quelle nuove.
     *
     * @param  array<string, mixed>  $overrides  risposte specifiche, es. ['api.telegram.org/*\/getChatMember' => Http::response(...)]
     */
    protected function fakeTelegram(array $overrides = []): void
    {
        Http::swap(new Factory());
        Http::fake($overrides + ['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    }

    /** Risposta finta di getChatMember con lo stato indicato. */
    protected function chatMemberStatus(string $status): array
    {
        return ['api.telegram.org/*/getChatMember' => Http::response(['ok' => true, 'result' => ['status' => $status]])];
    }

    protected function setTopic(int|string $chatId = -1001, ?int $thread = 77): void
    {
        TelegramSetting::put(TelegramSetting::GROUP_CHAT, (string) $chatId);
        TelegramSetting::put(TelegramSetting::TOPIC, $thread !== null ? (string) $thread : '');
    }

    protected function linkTelegram(User $user, int $telegramUserId, ?string $username = 'tester'): TelegramLink
    {
        return TelegramLink::create(['user_id' => $user->id, 'telegram_user_id' => $telegramUserId, 'telegram_username' => $username]);
    }

    protected function webhook(array $update, ?string $secret = 'test-secret'): TestResponse
    {
        return $this->postJson(
            route('telegram.webhook'),
            $update,
            $secret !== null ? ['X-Telegram-Bot-Api-Secret-Token' => $secret] : []
        );
    }

    protected function privateMessage(int $fromId, string $text, ?string $username = 'tester'): array
    {
        return [
            'update_id' => $this->telegramUpdateId++,
            'message' => [
                'message_id' => 10,
                'from' => array_filter(['id' => $fromId, 'is_bot' => false, 'username' => $username]),
                'chat' => ['id' => $fromId, 'type' => 'private'],
                'text' => $text,
            ],
        ];
    }

    protected function groupMessage(int $fromId, string $text, int $chatId = -1001, ?int $thread = 77, array $extra = []): array
    {
        return [
            'update_id' => $this->telegramUpdateId++,
            'message' => array_filter([
                'message_id' => 10,
                'from' => ['id' => $fromId, 'is_bot' => false, 'username' => 'tester'],
                'chat' => ['id' => $chatId, 'type' => 'supergroup'],
                'text' => $text,
                'is_topic_message' => $thread !== null ? true : null,
                'message_thread_id' => $thread,
            ] + $extra, fn ($v) => $v !== null),
        ];
    }

    /**
     * Pressione di un pulsante inline (chat privata se $chatId è positivo, altrimenti gruppo).
     * Non si può chiamare `callback()`: in PHPUnit esiste già come metodo `final` di Assert.
     */
    protected function callbackQuery(int $fromId, string $data, int $chatId, ?int $thread = null, int $messageId = 5): array
    {
        return [
            'update_id' => $this->telegramUpdateId++,
            'callback_query' => [
                'id' => 'cb'.$this->telegramUpdateId,
                'from' => ['id' => $fromId, 'is_bot' => false, 'username' => 'tester'],
                'data' => $data,
                'message' => array_filter([
                    'message_id' => $messageId,
                    'chat' => ['id' => $chatId, 'type' => $chatId > 0 ? 'private' : 'supergroup'],
                    'is_topic_message' => $thread !== null ? true : null,
                    'message_thread_id' => $thread,
                ], fn ($v) => $v !== null),
            ],
        ];
    }

    /**
     * Parametri delle chiamate fatte a un metodo delle Bot API (es. 'sendMessage'), nell'ordine.
     *
     * @return list<array>
     */
    protected function telegramCalls(string $method): array
    {
        return Http::recorded()
            ->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $request) => str_ends_with($request->url(), '/'.$method))
            ->map(fn (Request $request) => $request->data())
            ->values()
            ->all();
    }

    // -- Conversazione in chat privata ----------------------------------------------------------

    /** L'utente Telegram $tgId scrive $text al bot in privato. */
    protected function say(int $tgId, string $text): void
    {
        $this->webhook($this->privateMessage($tgId, $text))->assertOk();
    }

    /** L'utente preme un pulsante con questo callback_data (in privato l'id della chat è quello dell'utente). */
    protected function pressData(int $tgId, string $data): void
    {
        $this->webhook($this->callbackQuery($tgId, $data, $tgId))->assertOk();
    }

    /** Ultimo messaggio (nuovo o modificato) che il bot ha mostrato nella chat privata $chatId. */
    protected function lastBotCall(int $chatId): array
    {
        return Http::recorded()
            ->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/sendMessage') || str_ends_with($r->url(), '/editMessageText'))
            ->map(fn (Request $r) => $r->data())
            ->filter(fn (array $d) => (string) ($d['chat_id'] ?? '') === (string) $chatId)
            ->values()
            ->last() ?? [];
    }

    protected function lastBotText(int $chatId): string
    {
        return $this->lastBotCall($chatId)['text'] ?? '';
    }

    /** @return list<array> pulsanti (callback_data o url) dell'ultimo messaggio, in ordine */
    protected function lastButtons(int $chatId): array
    {
        return collect($this->lastBotCall($chatId)['reply_markup']['inline_keyboard'] ?? [])->flatten(1)->values()->all();
    }

    /** @return list<string> callback_data dei pulsanti dell'ultimo messaggio */
    protected function lastCallbackData(int $chatId): array
    {
        return array_values(array_filter(array_column($this->lastButtons($chatId), 'callback_data')));
    }

    /** Ultima risposta a una pressione di pulsante (answerCallbackQuery). */
    protected function lastAnswer(): array
    {
        return collect($this->telegramCalls('answerCallbackQuery'))->last() ?? [];
    }

    /** @return list<string> testi dei messaggi inviati */
    protected function sentTexts(): array
    {
        return array_map(fn (array $call) => $call['text'], $this->telegramCalls('sendMessage'));
    }

    protected function assertAnyTextContains(string $needle): void
    {
        $this->assertTrue(
            collect($this->sentTexts())->contains(fn (string $t) => str_contains($t, $needle)),
            "Nessun messaggio contiene «{$needle}». Inviati: ".json_encode($this->sentTexts(), JSON_UNESCAPED_UNICODE)
        );
    }

    /** Estrae dal testo di un messaggio il token del link di collegamento. */
    protected function extractLinkToken(string $text): string
    {
        $this->assertSame(1, preg_match('#/telegram/link/([A-Za-z0-9]{40})#', $text, $m), 'Nel messaggio manca il link di collegamento.');

        return $m[1];
    }
}
