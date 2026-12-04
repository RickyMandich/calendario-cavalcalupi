<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Group;
use App\Models\TelegramSetting;
use App\Models\User;
use App\Services\Telegram\TelegramNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\Concerns\CreatesRooms;
use Tests\Concerns\FakesTelegram;
use Tests\TestCase;

/**
 * Notifiche nel topic del gruppo: creazione, annullamento, spostamenti, scambi, richieste in attesa, import.
 */
class TelegramNotificationsTest extends TestCase
{
    use CreatesRooms;
    use FakesTelegram;
    use RefreshDatabase;

    private Group $gA;
    private Group $gB;
    private User $uA;
    private User $uB;
    private $thu;
    private $fri;
    private $sat;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake(); // le email di spostamento/scambio non c'entrano qui

        $this->createRoom(1, [4, 5, 6]);
        $this->thu = $this->nextWeekday(4);
        $this->fri = $this->nextWeekday(5);
        $this->sat = $this->nextWeekday(6);

        foreach (['A', 'B'] as $n) {
            $group = Group::create(['name' => 'Gruppo '.$n, 'is_active' => true]);
            $user = $this->makeUser();
            $group->addUser($user);
            $group->setSessionManager($user, true);
            $this->{'g'.$n} = $group;
            $this->{'u'.$n} = $user;
        }

        $this->enableTelegram();
        $this->setTopic(-1001, 77);
    }

    /** @return list<array> messaggi inviati al topic del gruppo */
    private function groupMessages(): array
    {
        return array_values(array_filter(
            $this->telegramCalls('sendMessage'),
            fn (array $c) => (string) $c['chat_id'] === '-1001'
        ));
    }

    private function silent(array $call): bool
    {
        return (bool) ($call['disable_notification'] ?? false);
    }

    public function test_a_new_session_is_announced_in_the_topic_with_sound(): void
    {
        $this->makeSession($this->gA, $this->thu, '21:30', '23:59', 'Tomba dell\'Annientamento');

        $messages = $this->groupMessages();
        $this->assertCount(1, $messages);
        $this->assertSame(77, $messages[0]['message_thread_id']);
        $this->assertSame('HTML', $messages[0]['parse_mode']);
        $this->assertStringContainsString('Nuova sessione', $messages[0]['text']);
        $this->assertStringContainsString('Gruppo A · Tomba dell&#039;Annientamento', $messages[0]['text']);
        $this->assertStringContainsString('21:30–23:59', $messages[0]['text']);
        $this->assertFalse($this->silent($messages[0]));
    }

    public function test_the_session_title_is_not_repeated_when_it_equals_the_group_name(): void
    {
        $this->makeSession($this->gA, $this->thu, '21:30', '23:59', 'Gruppo A');

        $text = $this->groupMessages()[0]['text'];
        $this->assertStringNotContainsString('Gruppo A · Gruppo A', $text);
    }

    public function test_assemblies_and_association_events_are_announced(): void
    {
        $this->makeEvent('assembly', $this->sat, '15:00', '18:00', 'Assemblea di dicembre');
        $this->makeEvent('association_event', $this->sat, '19:00', '20:00', 'Cena sociale');

        $texts = array_column($this->groupMessages(), 'text');
        $this->assertStringContainsString('Nuova assemblea', $texts[0]);
        $this->assertStringContainsString('Nuovo evento associativo', $texts[1]);
    }

    public function test_the_open_site_button_is_added_only_with_a_public_url(): void
    {
        $this->makeSession($this->gA, $this->thu);
        $this->assertArrayNotHasKey('reply_markup', $this->groupMessages()[0]); // APP_URL=localhost: Telegram lo rifiuterebbe

        URL::forceRootUrl('https://calendario.example.test');
        URL::forceScheme('https'); // forceRootUrl da solo non cambia lo schema delle route
        $this->makeSession($this->gB, $this->fri);

        $button = $this->groupMessages()[1]['reply_markup']['inline_keyboard'][0][0];
        $this->assertSame('Apri sul sito', $button['text']);
        $this->assertStringStartsWith('https://calendario.example.test/events/', $button['url']);
    }

    public function test_cancelling_a_session_is_announced_with_sound_and_says_the_spot_is_free(): void
    {
        $event = $this->makeSession($this->gA, $this->thu);
        $this->fakeTelegram(); // azzera le chiamate registrate

        $this->actingAs($this->uA)->delete(route('events.destroy', $event))->assertRedirect();

        $messages = $this->groupMessages();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('Sessione annullata', $messages[0]['text']);
        $this->assertStringContainsString('Il posto è libero', $messages[0]['text']);
        $this->assertFalse($this->silent($messages[0]));
    }

    public function test_a_direct_day_change_is_announced_silently_with_its_reason(): void
    {
        $event = $this->makeSession($this->gA, $this->thu, '21:00', '23:00');
        $this->fakeTelegram();

        $this->actingAs($this->uA)
            ->post(route('swap-requests.store', $event), ['target_date' => $this->sat->toDateString()])
            ->assertRedirect();

        $messages = $this->groupMessages();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('Sessione spostata', $messages[0]['text']);
        $this->assertStringContainsString('(orario invariato)', $messages[0]['text']);
        $this->assertStringContainsString('cambio giorno diretto', $messages[0]['text']);
        $this->assertTrue($this->silent($messages[0]));
    }

    public function test_a_full_day_request_is_announced_then_the_freed_spot_moves_it(): void
    {
        $evA = $this->makeSession($this->gA, $this->thu, '21:00', '23:00');
        $evB = $this->makeSession($this->gB, $this->fri, '21:00', '23:00');
        $this->fakeTelegram();

        // Il venerdì è pieno (1 posto): la richiesta resta in attesa e viene annunciata.
        $this->actingAs($this->uA)->post(route('swap-requests.store', $evA), ['target_date' => $this->fri->toDateString()]);

        $messages = $this->groupMessages();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('Richiesta in attesa', $messages[0]['text']);
        $this->assertStringContainsString('Gruppo A', $messages[0]['text']);
        $this->assertTrue($this->silent($messages[0]));

        // B annulla: A passa al venerdì.
        $this->actingAs($this->uB)->delete(route('events.destroy', $evB));

        $texts = array_column($this->groupMessages(), 'text');
        $this->assertTrue(collect($texts)->contains(fn ($t) => str_contains($t, 'Sessione annullata')));
        $this->assertTrue(collect($texts)->contains(fn ($t) => str_contains($t, 'Sessione spostata') && str_contains($t, 'si è liberato un posto')));
    }

    public function test_a_swap_between_two_groups_produces_one_single_message(): void
    {
        $evA = $this->makeSession($this->gA, $this->thu, '21:00', '23:00', 'Sessione A');
        $evB = $this->makeSession($this->gB, $this->fri, '18:30', '20:00', 'Sessione B');
        $this->fakeTelegram();

        $this->actingAs($this->uA)->post(route('swap-requests.store', $evA), ['target_date' => $this->fri->toDateString()]);
        $this->actingAs($this->uB)->post(route('swap-requests.store', $evB), ['target_date' => $this->thu->toDateString()]);

        // La sessione A è davvero passata al venerdì...
        $this->assertSame($this->fri->toDateString(), $evA->fresh()->start_time->toDateString());

        $texts = array_column($this->groupMessages(), 'text');
        $swap = array_values(array_filter($texts, fn ($t) => str_contains($t, 'Scambio tra gruppi')));

        // ...ma si annuncia una richiesta in attesa (la prima) e UN solo scambio (non due spostamenti).
        $this->assertCount(1, $swap);
        $this->assertStringContainsString('Sessione A', $swap[0]);
        $this->assertStringContainsString('Sessione B', $swap[0]);
        $this->assertCount(0, array_filter($texts, fn ($t) => str_contains($t, 'spostata')));
        $this->assertCount(1, array_filter($texts, fn ($t) => str_contains($t, 'Richiesta in attesa')));
    }

    public function test_title_or_description_changes_are_not_announced(): void
    {
        $event = $this->makeSession($this->gA, $this->thu);
        $this->fakeTelegram();

        $event->update(['title' => 'Nuovo titolo', 'description' => 'Nuova descrizione']);

        $this->assertCount(0, $this->telegramCalls('sendMessage'));
    }

    public function test_a_manual_time_change_by_staff_is_announced_as_moved(): void
    {
        $event = $this->makeSession($this->gA, $this->thu, '21:00', '23:00');
        $this->fakeTelegram();

        $event->update([
            'start_time' => $event->start_time->copy()->setTime(20, 0),
            'end_time' => $event->end_time->copy()->setTime(22, 0),
        ]);

        $messages = $this->groupMessages();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('Sessione spostata', $messages[0]['text']);
        $this->assertStringContainsString('21:00–23:00', $messages[0]['text']);
        $this->assertStringContainsString('20:00–22:00', $messages[0]['text']);
    }

    public function test_cancelling_a_finished_event_is_not_announced(): void
    {
        $event = Event::create([
            'title' => 'Vecchia sessione', 'type' => 'session', 'group_id' => $this->gA->id,
            'start_time' => now()->subDays(3), 'end_time' => now()->subDays(3)->addHours(2),
            'created_by' => User::factory()->create()->id,
        ]);
        $this->fakeTelegram();

        $event->delete();

        $this->assertCount(0, $this->telegramCalls('sendMessage'));
    }

    public function test_nothing_is_sent_when_the_transaction_is_rolled_back(): void
    {
        try {
            DB::transaction(function () {
                $this->makeSession($this->gA, $this->thu);
                throw new \RuntimeException('annullo');
            });
        } catch (\RuntimeException) {
        }

        $this->assertCount(0, $this->telegramCalls('sendMessage'));
        $this->assertSame(0, Event::count());
    }

    public function test_without_a_bot_token_nothing_is_sent_and_the_site_works_as_usual(): void
    {
        config(['services.telegram.token' => null]);

        $event = $this->makeSession($this->gA, $this->thu);
        $this->actingAs($this->uA)->delete(route('events.destroy', $event))->assertRedirect();

        Http::assertNothingSent();
    }

    public function test_muted_blocks_the_per_event_messages_and_the_import_summary_is_a_single_message(): void
    {
        $events = TelegramNotifier::muted(fn () => [
            $this->makeSession($this->gA, $this->thu),
            $this->makeSession($this->gB, $this->fri),
            $this->makeEvent('assembly', $this->sat, '15:00', '18:00'),
        ]);

        $this->assertCount(0, $this->telegramCalls('sendMessage'));

        app(TelegramNotifier::class)->importSummary($events);

        $messages = $this->groupMessages();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('Calendario aggiornato', $messages[0]['text']);
        $this->assertStringContainsString('2 sessioni', $messages[0]['text']);
        $this->assertStringContainsString('1 tra assemblee ed eventi associativi', $messages[0]['text']);
        $this->assertTrue($this->silent($messages[0]));
    }

    public function test_an_empty_import_sends_no_summary(): void
    {
        app(TelegramNotifier::class)->importSummary([]);

        $this->assertCount(0, $this->telegramCalls('sendMessage'));
    }

    public function test_without_a_topic_nothing_goes_to_the_group_and_staff_is_warned_once(): void
    {
        TelegramSetting::forget(TelegramSetting::GROUP_CHAT);
        TelegramSetting::forget(TelegramSetting::TOPIC);
        $this->linkTelegram($this->makeUser('CD'), 555);
        $this->linkTelegram($this->makeUser('Membro'), 556);

        $this->makeSession($this->gA, $this->thu);
        $this->makeSession($this->gB, $this->fri);

        $calls = $this->telegramCalls('sendMessage');
        $this->assertCount(1, $calls); // un solo avviso, solo al CD
        $this->assertSame(555, $calls[0]['chat_id']);
        $this->assertStringContainsString('/imposta_topic', $calls[0]['text']);
    }

    public function test_a_deleted_topic_is_forgotten_and_staff_is_warned(): void
    {
        $this->fakeTelegram(['api.telegram.org/*/sendMessage' => Http::sequence()
            ->push(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: message thread not found'], 400)
            ->push(['ok' => true, 'result' => []]),
        ]);
        $this->linkTelegram($this->makeUser('CD'), 555);

        $this->makeSession($this->gA, $this->thu);

        $this->assertNull(TelegramSetting::get(TelegramSetting::GROUP_CHAT));
        $this->assertNull(TelegramSetting::get(TelegramSetting::TOPIC));

        $warning = collect($this->telegramCalls('sendMessage'))->last();
        $this->assertSame(555, $warning['chat_id']);
        $this->assertStringContainsString('Notifiche Telegram ferme', $warning['text']);
    }

    public function test_a_telegram_failure_never_breaks_the_site(): void
    {
        $this->fakeTelegram(['api.telegram.org/*' => Http::response(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked'], 403)]);

        $event = $this->makeSession($this->gA, $this->thu);

        $this->actingAs($this->uA)->delete(route('events.destroy', $event))->assertRedirect();
        $this->assertSame(0, Event::count());
    }

    public function test_special_characters_in_titles_are_escaped_for_html(): void
    {
        $this->makeSession($this->gA, $this->thu, '21:00', '23:00', 'D&D <b>5e</b>');

        $text = $this->groupMessages()[0]['text'];
        $this->assertStringContainsString('D&amp;D &lt;b&gt;5e&lt;/b&gt;', $text);
        $this->assertStringNotContainsString('<b>5e</b>', $text);
    }
}
