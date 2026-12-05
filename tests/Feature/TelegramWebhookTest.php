<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\CreatesRooms;
use Tests\Concerns\FakesTelegram;
use Tests\TestCase;

/**
 * Webhook del bot: segreto, duplicati, gruppi non autorizzati, comandi per altri bot, ambito dei comandi.
 */
class TelegramWebhookTest extends TestCase
{
    use CreatesRooms;
    use FakesTelegram;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableTelegram();
    }

    public function test_missing_or_wrong_secret_is_rejected(): void
    {
        $this->webhook($this->privateMessage(555, '/aiuto'), null)->assertForbidden();
        $this->webhook($this->privateMessage(555, '/aiuto'), 'sbagliato')->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_without_a_configured_secret_every_call_is_rejected(): void
    {
        config(['services.telegram.webhook_secret' => null]);

        $this->webhook($this->privateMessage(555, '/aiuto'), '')->assertForbidden();
        $this->webhook($this->privateMessage(555, '/aiuto'), null)->assertForbidden();
    }

    public function test_valid_secret_works_without_csrf_token_and_replies_ok(): void
    {
        $this->webhook($this->privateMessage(555, '/aiuto'))->assertOk()->assertJson(['ok' => true]);

        $this->assertCount(1, $this->telegramCalls('sendMessage'));
    }

    public function test_the_same_update_is_handled_only_once(): void
    {
        $update = $this->privateMessage(555, '/aiuto');

        $this->webhook($update)->assertOk();
        $this->webhook($update)->assertOk();

        $this->assertCount(1, $this->telegramCalls('sendMessage'));
    }

    public function test_an_error_while_handling_still_answers_200(): void
    {
        // Telegram risponde 500 a ogni chiamata: il bot non riesce a rispondere ma il webhook non deve fallire.
        $this->fakeTelegram(['api.telegram.org/*' => Http::response(['ok' => false, 'error_code' => 500, 'description' => 'boom'], 500)]);

        $this->webhook($this->privateMessage(555, '/aiuto'))->assertOk();
    }

    public function test_the_bot_leaves_and_ignores_groups_other_than_the_configured_one(): void
    {
        $this->setTopic(-1001, 77);

        $this->webhook($this->groupMessage(1, '/settimana', -999, 5))->assertOk();

        $leave = $this->telegramCalls('leaveChat');
        $this->assertCount(1, $leave);
        $this->assertSame(-999, $leave[0]['chat_id']);
        $this->assertCount(0, $this->telegramCalls('sendMessage'));
    }

    public function test_being_added_to_another_group_makes_the_bot_leave(): void
    {
        $this->setTopic(-1001, 77);

        $this->webhook([
            'update_id' => 1,
            'my_chat_member' => [
                'chat' => ['id' => -777, 'type' => 'supergroup'],
                'new_chat_member' => ['status' => 'member'],
            ],
        ])->assertOk();

        $leave = $this->telegramCalls('leaveChat');
        $this->assertCount(1, $leave);
        $this->assertSame(-777, $leave[0]['chat_id']);
    }

    public function test_commands_addressed_to_another_bot_are_ignored(): void
    {
        $this->webhook($this->privateMessage(555, '/aiuto@un_altro_bot'))->assertOk();
        $this->assertCount(0, $this->telegramCalls('sendMessage'));

        $this->webhook($this->privateMessage(555, '/aiuto@cavalcalupi_bot'))->assertOk();
        $this->assertCount(1, $this->telegramCalls('sendMessage'));
    }

    public function test_group_commands_with_the_bot_username_are_handled_ignoring_case(): void
    {
        $this->setTopic(-1001, 77);

        $this->webhook($this->groupMessage(1, '/aiuto@Cavalcalupi_Bot'))->assertOk();
        $this->webhook($this->groupMessage(1, '/settimana@cavalcalupi_bot'))->assertOk();

        $this->assertCount(2, $this->telegramCalls('sendMessage'));
    }

    public function test_a_command_for_another_bot_is_logged(): void
    {
        Log::spy();

        $this->webhook($this->privateMessage(555, '/aiuto@un_altro_bot'))->assertOk();

        Log::shouldHaveReceived('info')->once();
    }

    public function test_the_configured_username_is_cleaned_from_at_sign_and_spaces(): void
    {
        $previous = $_SERVER['TELEGRAM_BOT_USERNAME'] ?? null;

        try {
            foreach (['@cavalcalupi_bot' => 'cavalcalupi_bot', '  cavalcalupi_bot ' => 'cavalcalupi_bot', '@' => null] as $raw => $expected) {
                $_SERVER['TELEGRAM_BOT_USERNAME'] = $raw;
                $this->assertSame($expected, (require config_path('services.php'))['telegram']['bot_username']);
            }
        } finally {
            if ($previous === null) {
                unset($_SERVER['TELEGRAM_BOT_USERNAME']);
            } else {
                $_SERVER['TELEGRAM_BOT_USERNAME'] = $previous;
            }
        }
    }

    public function test_messages_from_bots_are_ignored(): void
    {
        $update = $this->privateMessage(555, '/aiuto');
        $update['message']['from']['is_bot'] = true;

        $this->webhook($update)->assertOk();

        $this->assertCount(0, $this->telegramCalls('sendMessage'));
    }

    public function test_private_only_commands_in_the_group_point_to_the_private_chat(): void
    {
        $this->setTopic(-1001, 77);

        $this->webhook($this->groupMessage(1, '/collega'))->assertOk();

        $calls = $this->telegramCalls('sendMessage');
        $this->assertCount(1, $calls);
        $this->assertStringContainsString('chat privata', $calls[0]['text']);
        $this->assertSame(77, $calls[0]['message_thread_id']);
    }

    public function test_group_only_command_in_private_chat_is_explained(): void
    {
        $this->webhook($this->privateMessage(555, '/imposta_topic'))->assertOk();

        $this->assertAnyTextContains('dentro il topic del gruppo');
    }

    public function test_unlinked_users_cannot_use_commands_that_need_an_account(): void
    {
        $this->webhook($this->privateMessage(555, '/scollega'))->assertOk();

        $this->assertAnyTextContains('collega prima il tuo account');
    }

    public function test_help_lists_only_commands_available_in_the_context(): void
    {
        $this->webhook($this->privateMessage(555, '/aiuto'))->assertOk();
        $private = $this->sentTexts()[0];
        $this->assertStringContainsString('/collega', $private);
        $this->assertStringContainsString('/settimana', $private);
        $this->assertStringNotContainsString('/imposta_topic', $private);

        $this->setTopic(-1001, 77);
        $this->webhook($this->groupMessage(1, '/aiuto'))->assertOk();
        $group = $this->sentTexts()[1];
        $this->assertStringContainsString('/imposta_topic', $group);
        $this->assertStringNotContainsString('/collega', $group);
    }

    public function test_unknown_command_in_private_gets_a_hint_and_in_the_group_is_ignored(): void
    {
        $this->setTopic(-1001, 77);

        $this->webhook($this->privateMessage(555, '/boh'))->assertOk();
        $this->assertCount(1, $this->telegramCalls('sendMessage'));

        $this->webhook($this->groupMessage(1, '/boh'))->assertOk();
        $this->assertCount(1, $this->telegramCalls('sendMessage'));
    }
}
