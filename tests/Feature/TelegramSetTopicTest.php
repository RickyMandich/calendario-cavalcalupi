<?php

namespace Tests\Feature;

use App\Models\Group;
use App\Models\TelegramSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesRooms;
use Tests\Concerns\FakesTelegram;
use Tests\TestCase;

/**
 * /imposta_topic: serve essere CD/Admin collegato E amministratore del gruppo Telegram (comando e pulsante).
 */
class TelegramSetTopicTest extends TestCase
{
    use CreatesRooms;
    use FakesTelegram;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableTelegram($this->chatMemberStatus('administrator'));
    }

    public function test_linked_staff_who_is_group_admin_gets_the_button_in_the_same_topic(): void
    {
        $this->linkTelegram($this->makeUser('CD'), 555);

        $this->webhook($this->groupMessage(555, '/imposta_topic', -1001, 42))->assertOk();

        $calls = $this->telegramCalls('sendMessage');
        $this->assertCount(1, $calls);
        $this->assertSame(-1001, $calls[0]['chat_id']);
        $this->assertSame(42, $calls[0]['message_thread_id']);
        $this->assertSame('topic:set', $calls[0]['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $this->assertNull(TelegramSetting::get(TelegramSetting::GROUP_CHAT));
    }

    public function test_pressing_the_button_saves_group_and_topic(): void
    {
        $this->linkTelegram($this->makeUser('ADMIN'), 555);

        $this->webhook($this->callbackQuery(555, 'topic:set', -1001, 42))->assertOk();

        $this->assertSame('-1001', TelegramSetting::get(TelegramSetting::GROUP_CHAT));
        $this->assertSame('42', TelegramSetting::get(TelegramSetting::TOPIC));
        $this->assertCount(1, $this->telegramCalls('editMessageText'));
        $this->assertCount(1, $this->telegramCalls('answerCallbackQuery'));
    }

    public function test_a_group_without_topics_is_saved_with_an_empty_topic(): void
    {
        $this->linkTelegram($this->makeUser('CD'), 555);

        $this->webhook($this->callbackQuery(555, 'topic:set', -1001, null))->assertOk();

        $this->assertSame('-1001', TelegramSetting::get(TelegramSetting::GROUP_CHAT));
        $this->assertSame('', TelegramSetting::get(TelegramSetting::TOPIC));
    }

    public function test_after_setting_the_topic_notifications_go_there(): void
    {
        $this->linkTelegram($this->makeUser('CD'), 555);
        $this->webhook($this->callbackQuery(555, 'topic:set', -1001, 42))->assertOk();

        $group = Group::create(['name' => 'Gruppo A', 'is_active' => true]);
        $this->makeSession($group, $this->nextWeekday(4));

        $notification = collect($this->telegramCalls('sendMessage'))->last();
        $this->assertSame('-1001', (string) $notification['chat_id']);
        $this->assertSame(42, $notification['message_thread_id']);
        $this->assertStringContainsString('Nuova sessione', $notification['text']);
    }

    public function test_unlinked_user_is_asked_to_link_first(): void
    {
        $this->webhook($this->groupMessage(555, '/imposta_topic'))->assertOk();

        $calls = $this->telegramCalls('sendMessage');
        $this->assertCount(1, $calls);
        $this->assertStringContainsString('/collega', $calls[0]['text']);
        $this->assertArrayNotHasKey('reply_markup', $calls[0]);
    }

    public function test_linked_member_who_is_not_staff_is_refused(): void
    {
        $this->linkTelegram($this->makeUser('Membro'), 555);

        $this->webhook($this->groupMessage(555, '/imposta_topic'))->assertOk();

        $this->assertAnyTextContains('CD o Admin');
        $this->assertNull(TelegramSetting::get(TelegramSetting::GROUP_CHAT));
    }

    public function test_staff_who_is_not_a_telegram_group_admin_is_refused(): void
    {
        $this->fakeTelegram($this->chatMemberStatus('member'));
        $this->linkTelegram($this->makeUser('CD'), 555);

        $this->webhook($this->groupMessage(555, '/imposta_topic'))->assertOk();

        $this->assertAnyTextContains('amministratore del gruppo Telegram');
    }

    public function test_the_button_pressed_by_someone_without_rights_changes_nothing(): void
    {
        $this->linkTelegram($this->makeUser('Membro'), 555);

        $this->webhook($this->callbackQuery(555, 'topic:set', -1001, 42))->assertOk();

        $this->assertNull(TelegramSetting::get(TelegramSetting::GROUP_CHAT));
        $answers = $this->telegramCalls('answerCallbackQuery');
        $this->assertCount(1, $answers);
        $this->assertTrue($answers[0]['show_alert']);
        $this->assertCount(0, $this->telegramCalls('editMessageText'));
    }

    public function test_anonymous_group_admin_is_refused(): void
    {
        $this->linkTelegram($this->makeUser('CD'), 555);

        $this->webhook($this->groupMessage(1087968824, '/imposta_topic', -1001, 42, ['sender_chat' => ['id' => -1001]]))->assertOk();

        $this->assertAnyTextContains('account personale');
        $this->assertNull(TelegramSetting::get(TelegramSetting::GROUP_CHAT));
    }

    public function test_when_the_status_cannot_be_verified_nothing_is_saved(): void
    {
        $this->fakeTelegram(['api.telegram.org/*/getChatMember' => Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request'], 400)]);
        $this->linkTelegram($this->makeUser('CD'), 555);

        $this->webhook($this->callbackQuery(555, 'topic:set', -1001, 42))->assertOk();

        $this->assertNull(TelegramSetting::get(TelegramSetting::GROUP_CHAT));
    }

    public function test_a_different_group_is_refused_once_one_is_configured(): void
    {
        $this->linkTelegram($this->makeUser('CD'), 555);
        $this->setTopic(-1001, 42);

        $this->webhook($this->groupMessage(555, '/imposta_topic', -2002, 9))->assertOk();

        $this->assertSame('-1001', TelegramSetting::get(TelegramSetting::GROUP_CHAT));
        $this->assertCount(1, $this->telegramCalls('leaveChat'));
    }

    public function test_the_topic_can_be_moved_within_the_configured_group(): void
    {
        $this->linkTelegram($this->makeUser('CD'), 555);
        $this->setTopic(-1001, 42);

        $this->webhook($this->callbackQuery(555, 'topic:set', -1001, 43))->assertOk();

        $this->assertSame('43', TelegramSetting::get(TelegramSetting::TOPIC));
    }
}
