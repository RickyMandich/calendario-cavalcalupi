<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Group;
use App\Models\TelegramSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesRooms;
use Tests\Concerns\FakesTelegram;
use Tests\TestCase;

/**
 * /settimana: sessioni della settimana corrente (lunedì-domenica), nel topic collegato o in privato.
 *
 * I dati si preparano con il bot spento (token vuoto) così le notifiche di creazione non sporcano le chiamate
 * registrate; poi `ready()` accende il bot e imposta il topic.
 */
class TelegramWeekCommandTest extends TestCase
{
    use CreatesRooms;
    use FakesTelegram;
    use RefreshDatabase;

    private Group $gA;
    private Group $gB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gA = Group::create(['name' => 'Gruppo A', 'is_active' => true]);
        $this->gB = Group::create(['name' => 'Gruppo B', 'is_active' => true]);
    }

    private function weekDay(int $offsetFromMonday, int $weeks = 0)
    {
        return now()->startOfWeek()->addWeeks($weeks)->addDays($offsetFromMonday);
    }

    // Attenzione ai nomi: `session()` esiste già nei test di Laravel (InteractsWithSession).
    private function prepareSession(Group $group, $day, string $start = '21:30', string $end = '23:59', string $title = 'Sessione'): Event
    {
        $this->botOff();

        return $this->makeSession($group, $day, $start, $end, $title);
    }

    private function botOff(): void
    {
        config(['services.telegram.token' => null]);
    }

    private function ready(): void
    {
        $this->enableTelegram();
        $this->setTopic(-1001, 77);
    }

    public function test_group_in_the_linked_topic_shows_this_week_only(): void
    {
        $this->prepareSession($this->gA, $this->weekDay(3), '21:30', '23:59', 'Tomba');
        $this->prepareSession($this->gB, $this->weekDay(4), '21:30', '23:59', 'Strahd');
        $this->prepareSession($this->gA, $this->weekDay(3, 1), '21:30', '23:59', 'Della prossima settimana');
        $this->prepareSession($this->gA, $this->weekDay(3, -1), '21:30', '23:59', 'Della scorsa settimana');
        $this->ready();

        $this->webhook($this->groupMessage(1, '/settimana'))->assertOk();

        $calls = $this->telegramCalls('sendMessage');
        $this->assertCount(1, $calls);
        $this->assertSame(77, $calls[0]['message_thread_id']);

        $text = $calls[0]['text'];
        $this->assertStringContainsString('Settimana dal', $text);
        $this->assertStringContainsString('Gruppo A · Tomba', $text);
        $this->assertStringContainsString('Gruppo B · Strahd', $text);
        $this->assertStringContainsString('21:30–23:59', $text);
        $this->assertStringNotContainsString('prossima settimana', $text);
        $this->assertStringNotContainsString('scorsa settimana', $text);
    }

    public function test_events_are_grouped_by_day_in_order_with_assemblies_marked(): void
    {
        $this->prepareSession($this->gA, $this->weekDay(4), '21:30', '23:59', 'Venerdi');
        $this->prepareSession($this->gB, $this->weekDay(3), '21:30', '23:59', 'Giovedi');
        $this->makeEvent('assembly', $this->weekDay(5), '15:00', '18:00', 'Assemblea di dicembre');
        $this->ready();

        $this->webhook($this->groupMessage(1, '/settimana'))->assertOk();

        $text = $this->sentTexts()[0];
        $this->assertLessThan(strpos($text, 'Venerdi'), strpos($text, 'Giovedi'));
        $this->assertLessThan(strpos($text, 'Assemblea di dicembre'), strpos($text, 'Venerdi'));
        $this->assertStringContainsString('📢 15:00–18:00 · Assemblea di dicembre', $text);
        $this->assertStringContainsString('<b>Giovedì', $text);
    }

    public function test_an_empty_week_says_so(): void
    {
        $this->ready();

        $this->webhook($this->groupMessage(1, '/settimana'))->assertOk();

        $this->assertAnyTextContains('Nessuna sessione in programma');
    }

    public function test_the_group_command_is_ignored_outside_the_linked_topic(): void
    {
        $this->ready();

        $this->webhook($this->groupMessage(1, '/settimana', -1001, 99))->assertOk(); // altro topic
        $this->webhook($this->groupMessage(1, '/settimana', -1001, null))->assertOk(); // topic generale

        $this->assertCount(0, $this->telegramCalls('sendMessage'));
    }

    public function test_the_group_command_is_ignored_when_no_topic_is_configured(): void
    {
        $this->ready();
        TelegramSetting::forget(TelegramSetting::GROUP_CHAT);

        $this->webhook($this->groupMessage(1, '/settimana'))->assertOk();

        $this->assertCount(0, $this->telegramCalls('sendMessage'));
    }

    public function test_the_mine_argument_is_ignored_in_the_group_and_everything_is_shown(): void
    {
        $this->prepareSession($this->gA, $this->weekDay(3), '21:30', '23:59', 'Tomba');
        $this->prepareSession($this->gB, $this->weekDay(4), '21:30', '23:59', 'Strahd');
        $this->ready();
        $this->linkTelegram($this->makeUser('Membro'), 555);

        $this->webhook($this->groupMessage(555, '/settimana mie'))->assertOk();

        $text = $this->sentTexts()[0];
        $this->assertStringContainsString('Gruppo A', $text);
        $this->assertStringContainsString('Gruppo B', $text);
    }

    public function test_private_without_arguments_shows_everything_even_to_unlinked_users(): void
    {
        $this->prepareSession($this->gA, $this->weekDay(3), '21:30', '23:59', 'Tomba');
        $this->prepareSession($this->gB, $this->weekDay(4), '21:30', '23:59', 'Strahd');
        $this->ready();

        $this->webhook($this->privateMessage(555, '/settimana'))->assertOk();

        $calls = $this->telegramCalls('sendMessage');
        $this->assertSame(555, $calls[0]['chat_id']);
        $this->assertArrayNotHasKey('message_thread_id', $calls[0]);
        $this->assertStringContainsString('Gruppo A', $calls[0]['text']);
        $this->assertStringContainsString('Gruppo B', $calls[0]['text']);
    }

    public function test_private_mine_filters_on_the_users_groups_and_keeps_assemblies(): void
    {
        $this->prepareSession($this->gA, $this->weekDay(3), '21:30', '23:59', 'Tomba');
        $this->prepareSession($this->gB, $this->weekDay(4), '21:30', '23:59', 'Strahd');
        $this->makeEvent('assembly', $this->weekDay(5), '15:00', '18:00', 'Assemblea');
        $this->ready();

        $user = $this->makeUser();
        $this->gA->addUser($user);
        $this->linkTelegram($user, 555);

        $this->webhook($this->privateMessage(555, '/settimana mie'))->assertOk();

        $text = $this->sentTexts()[0];
        $this->assertStringContainsString('i miei gruppi', $text);
        $this->assertStringContainsString('Gruppo A · Tomba', $text);
        $this->assertStringNotContainsString('Gruppo B', $text);
        $this->assertStringContainsString('Assemblea', $text);
    }

    public function test_private_mine_asks_unlinked_users_to_link_first(): void
    {
        $this->ready();

        $this->webhook($this->privateMessage(555, '/settimana mie'))->assertOk();

        $this->assertAnyTextContains('collega prima il tuo account');
    }

    public function test_a_long_week_is_split_into_several_messages_within_the_limit(): void
    {
        $this->botOff();
        $monday = $this->weekDay(0)->startOfDay();
        for ($i = 0; $i < 60; $i++) {
            Event::create([
                'title' => str_repeat('x', 100).$i,
                'type' => 'session',
                'group_id' => $this->gA->id,
                'start_time' => $monday->copy()->addMinutes($i),
                'end_time' => $monday->copy()->addMinutes($i)->addHours(2),
                'created_by' => User::factory()->create()->id,
            ]);
        }
        $this->ready();

        $this->webhook($this->privateMessage(555, '/settimana'))->assertOk();

        $texts = $this->sentTexts();
        $this->assertGreaterThan(1, count($texts));
        foreach ($texts as $text) {
            $this->assertLessThanOrEqual(4096, mb_strlen($text));
        }
        $this->assertSame(60, substr_count(implode("\n", $texts), '• '));
    }
}
