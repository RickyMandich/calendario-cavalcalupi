<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventLog;
use App\Models\Group;
use App\Models\SessionSwapRequest;
use App\Models\TelegramConversation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CreatesRooms;
use Tests\Concerns\FakesTelegram;
use Tests\TestCase;

/**
 * Comandi a passi in chat privata (/nuova, /sposta, /annulla, /modifica, /richieste, «Offri scambio»):
 * stesse regole e stessi permessi del sito, perché passano da App\Actions\* e SessionSwapService.
 */
class TelegramSessionCommandsTest extends TestCase
{
    use CreatesRooms;
    use FakesTelegram;
    use RefreshDatabase;

    private const A = 111; // responsabile (gestione sessioni) del gruppo A
    private const B = 222; // responsabile del gruppo B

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
        Notification::fake();

        $this->createRoom(1, [4, 5, 6]);
        $this->thu = $this->nextWeekday(4);
        $this->fri = $this->nextWeekday(5);
        $this->sat = $this->nextWeekday(6);

        foreach (['A', 'B'] as $n) {
            $group = Group::create(['name' => 'Gruppo '.$n, 'is_active' => true]);
            $user = $this->makeUser('Membro', ['name' => 'Resp '.$n]);
            $group->addUser($user);
            $group->setSessionManager($user, true);
            $this->{'g'.$n} = $group;
            $this->{'u'.$n} = $user;
        }

        $this->enableTelegram();
        $this->setTopic(-1001, 77);
        $this->linkTelegram($this->uA, self::A);
        $this->linkTelegram($this->uB, self::B);
    }

    /** @return list<array> messaggi inviati al topic del gruppo */
    private function groupMessages(): array
    {
        return array_values(array_filter(
            $this->telegramCalls('sendMessage'),
            fn (array $c) => (string) $c['chat_id'] === '-1001'
        ));
    }

    private function groupMessageWith(string $needle): ?array
    {
        return collect($this->groupMessages())->first(fn (array $c) => str_contains($c['text'], $needle));
    }

    // ---------------------------------------------------------------------------------------------
    // /nuova
    // ---------------------------------------------------------------------------------------------

    public function test_nuova_creates_a_session_step_by_step(): void
    {
        $day = $this->thu->toDateString();

        $this->say(self::A, '/nuova');
        $this->assertStringContainsString('Per quale giorno', $this->lastBotText(self::A));
        $this->assertContains('n:x', $this->lastCallbackData(self::A));

        $this->pressData(self::A, 'n:d:'.$day);
        $this->assertStringContainsString('Che orario', $this->lastBotText(self::A));

        $this->pressData(self::A, 'n:t');
        $this->assertStringContainsString('Che titolo', $this->lastBotText(self::A));

        $this->say(self::A, 'Tomba dell\'Annientamento');
        $summary = $this->lastBotText(self::A);
        $this->assertStringContainsString('Confermi', $summary);
        $this->assertStringContainsString('Gruppo A', $summary);
        $this->assertStringContainsString('21:30–00:00', $summary);

        $this->assertSame(0, Event::where('type', 'session')->count(), 'Prima della conferma non si crea nulla');

        $this->pressData(self::A, 'n:ok');

        $event = Event::where('title', 'Tomba dell\'Annientamento')->first();
        $this->assertNotNull($event);
        $this->assertSame($this->gA->id, $event->group_id);
        $this->assertSame($this->uA->id, $event->created_by);
        $this->assertSame($day.' 21:30', $event->start_time->format('Y-m-d H:i'));
        $this->assertSame($this->thu->copy()->addDay()->toDateString().' 00:00', $event->end_time->format('Y-m-d H:i'));
        $this->assertStringContainsString('✅ Sessione creata', $this->lastBotText(self::A));
        $this->assertSame(0, TelegramConversation::count());

        $announcement = $this->groupMessageWith('Nuova sessione');
        $this->assertNotNull($announcement, 'Il gruppo Telegram riceve la comunicazione finale');
        $this->assertSame(77, $announcement['message_thread_id']);
    }

    public function test_nuova_accepts_a_typed_time_and_rejects_nonsense(): void
    {
        $this->say(self::A, '/nuova');
        $this->pressData(self::A, 'n:d:'.$this->fri->toDateString());

        $this->say(self::A, 'boh');
        $this->assertStringContainsString('Non ho capito l\'orario', $this->lastBotText(self::A));

        $this->say(self::A, '25:00-26:00');
        $this->assertStringContainsString('Non ho capito l\'orario', $this->lastBotText(self::A));

        $this->say(self::A, '20:00-22:30');
        $this->assertStringContainsString('Che titolo', $this->lastBotText(self::A));

        $this->pressData(self::A, 'n:tt'); // usa il nome del gruppo come titolo
        $this->pressData(self::A, 'n:ok');

        $event = Event::where('type', 'session')->first();
        $this->assertSame('Gruppo A', $event->title);
        $this->assertSame('20:00', $event->start_time->format('H:i'));
        $this->assertSame('22:30', $event->end_time->format('H:i'));
        $this->assertSame($this->fri->toDateString(), $event->end_time->toDateString());
    }

    public function test_nuova_asks_which_group_when_the_user_manages_several(): void
    {
        $this->gB->addUser($this->uA);
        $this->gB->setSessionManager($this->uA, true);

        $this->say(self::A, '/nuova');

        $this->assertStringContainsString('Per quale gruppo', $this->lastBotText(self::A));
        $this->assertEqualsCanonicalizing(
            ['n:g:'.$this->gA->id, 'n:g:'.$this->gB->id, 'n:x'],
            $this->lastCallbackData(self::A)
        );

        $this->pressData(self::A, 'n:g:'.$this->gB->id);
        $this->assertStringContainsString('Per quale giorno', $this->lastBotText(self::A));
    }

    public function test_nuova_does_not_offer_groups_the_user_cannot_manage(): void
    {
        $this->gB->addUser($this->uA); // membro di B ma senza il permesso di gestione sessioni

        $this->say(self::A, '/nuova');
        // un solo gruppo gestibile: si salta la scelta del gruppo
        $this->assertStringContainsString('Per quale giorno', $this->lastBotText(self::A));

        $this->pressData(self::A, 'n:g:'.$this->gB->id);
        $this->assertStringContainsString('Questo passaggio non è più valido', $this->lastAnswer()['text']);
    }

    public function test_nuova_is_refused_without_the_session_management_permission(): void
    {
        $member = $this->makeUser('Membro');
        $this->gA->addUser($member);
        $this->linkTelegram($member, 333);

        $this->say(333, '/nuova');

        $this->assertStringContainsString('Non puoi creare sessioni', $this->lastBotText(333));
        $this->assertSame(0, TelegramConversation::count());
    }

    public function test_staff_can_create_sessions_for_any_group(): void
    {
        $cd = $this->makeUser('CD');
        $this->linkTelegram($cd, 333);

        $this->say(333, '/nuova');

        $this->assertEqualsCanonicalizing(
            ['n:g:'.$this->gA->id, 'n:g:'.$this->gB->id, 'n:x'],
            $this->lastCallbackData(333)
        );
    }

    public function test_rule_violations_are_explained_and_nothing_is_created(): void
    {
        $this->makeEvent('assembly', $this->thu, '21:00', '23:00', 'Assemblea di dicembre');

        $this->say(self::A, '/nuova');
        $this->pressData(self::A, 'n:d:'.$this->thu->toDateString());
        $this->pressData(self::A, 'n:t'); // 21:30–00:00 si sovrappone all'assemblea
        $this->say(self::A, 'Tomba');
        $this->pressData(self::A, 'n:ok');

        $this->assertStringContainsString('assemblea', $this->lastBotText(self::A));
        $this->assertSame(0, Event::where('type', 'session')->count());
        $this->assertSame(0, TelegramConversation::count());
    }

    public function test_a_day_that_became_full_cannot_be_chosen(): void
    {
        $this->say(self::A, '/nuova');
        $this->makeSession($this->gB, $this->thu); // nel frattempo qualcuno prende l'unico posto

        $this->pressData(self::A, 'n:d:'.$this->thu->toDateString());

        $this->assertTrue($this->lastAnswer()['show_alert']);
        $this->assertStringContainsString('non ha più posti', $this->lastAnswer()['text']);
        $this->assertSame('date', TelegramConversation::first()->step);
    }

    public function test_the_new_session_button_of_the_group_skips_the_day_choice(): void
    {
        $this->say(self::A, '/start new_'.$this->thu->toDateString());

        $text = $this->lastBotText(self::A);
        $this->assertStringContainsString('Che orario', $text);
        $this->assertStringContainsString('Giorno scelto', $text);
    }

    public function test_the_new_session_button_for_a_full_day_falls_back_to_the_day_list(): void
    {
        $this->makeSession($this->gB, $this->thu);

        $this->say(self::A, '/start new_'.$this->thu->toDateString());

        $this->assertStringContainsString('non ha più posti liberi', $this->lastBotText(self::A));
        $this->assertStringContainsString('Per quale giorno', $this->lastBotText(self::A));
    }

    public function test_deep_links_need_a_linked_account(): void
    {
        $this->say(999, '/start new_'.$this->thu->toDateString());

        $this->assertStringContainsString('collega prima il tuo account', $this->lastBotText(999));
        $this->assertSame(0, TelegramConversation::count());
    }

    public function test_changing_permissions_in_the_middle_of_a_flow_is_respected(): void
    {
        $this->say(self::A, '/nuova');
        $this->pressData(self::A, 'n:d:'.$this->thu->toDateString());
        $this->pressData(self::A, 'n:t');
        $this->say(self::A, 'Tomba');

        $this->gA->setSessionManager($this->uA, false); // il CD toglie il permesso mentre l'utente sta compilando

        $this->pressData(self::A, 'n:ok');

        $this->assertStringContainsString('Non hai il permesso', $this->lastBotText(self::A));
        $this->assertSame(0, Event::where('type', 'session')->count());
    }

    // ---------------------------------------------------------------------------------------------
    // Interruzione, scadenza, pulsanti vecchi
    // ---------------------------------------------------------------------------------------------

    public function test_cancel_button_stops_the_flow(): void
    {
        $this->say(self::A, '/nuova');
        $this->assertSame(1, TelegramConversation::count());

        $this->pressData(self::A, 'n:x');

        $this->assertStringContainsString('Operazione annullata', $this->lastBotText(self::A));
        $this->assertSame(0, TelegramConversation::count());
    }

    public function test_a_new_command_replaces_the_flow_in_progress(): void
    {
        $this->say(self::A, '/nuova');
        $this->makeSession($this->gA, $this->thu);
        $this->say(self::A, '/annulla');

        $this->assertSame(1, TelegramConversation::count());
        $this->assertSame('a', TelegramConversation::first()->flow);
    }

    public function test_flows_expire_after_a_while(): void
    {
        $this->say(self::A, '/nuova');
        TelegramConversation::query()->update(['expires_at' => now()->subMinute()]);

        $this->say(self::A, 'Tomba');
        $this->assertStringContainsString('Non ho capito', $this->lastBotText(self::A));

        $this->pressData(self::A, 'n:t');
        $this->assertStringContainsString('scaduta', $this->lastAnswer()['text']);
    }

    public function test_old_buttons_without_a_flow_in_progress_are_refused(): void
    {
        $this->pressData(self::A, 'n:ok');

        $this->assertTrue($this->lastAnswer()['show_alert']);
        $this->assertStringContainsString('scaduta', $this->lastAnswer()['text']);
        $this->assertSame(0, Event::count());
    }

    public function test_buttons_of_unlinked_users_are_refused(): void
    {
        $this->pressData(999, 'n:g:1');

        $this->assertTrue($this->lastAnswer()['show_alert']);
        $this->assertStringContainsString('Collega prima il tuo account', $this->lastAnswer()['text']);
    }

    public function test_free_text_without_a_flow_gets_a_hint(): void
    {
        $this->say(self::A, 'ciao');

        $this->assertStringContainsString('Non ho capito', $this->lastBotText(self::A));
    }

    public function test_session_commands_are_private_and_need_an_account(): void
    {
        $this->webhook($this->groupMessage(self::A, '/nuova'))->assertOk();
        $this->assertStringContainsString('chat privata', $this->sentTexts()[0]);

        $this->say(999, '/nuova');
        $this->assertStringContainsString('collega prima il tuo account', $this->lastBotText(999));
    }

    // ---------------------------------------------------------------------------------------------
    // /sposta e «Offri scambio»
    // ---------------------------------------------------------------------------------------------

    public function test_sposta_moves_a_session_directly_to_a_free_day(): void
    {
        $event = $this->makeSession($this->gA, $this->thu, '21:00', '23:00', 'Tomba');

        $this->say(self::A, '/sposta');
        $this->assertContains('s:e:'.$event->id, $this->lastCallbackData(self::A));

        $this->pressData(self::A, 's:e:'.$event->id);
        $days = $this->lastCallbackData(self::A);
        $this->assertContains('s:d:'.$this->sat->toDateString(), $days);
        $this->assertNotContains('s:d:'.$this->thu->toDateString(), $days, 'Il giorno attuale non si propone');

        $this->pressData(self::A, 's:d:'.$this->sat->toDateString());
        $this->assertStringContainsString('Confermi', $this->lastBotText(self::A));
        $this->assertSame($this->thu->toDateString(), $event->fresh()->start_time->toDateString(), 'Prima della conferma non si sposta nulla');

        $this->pressData(self::A, 's:ok');

        $event->refresh();
        $this->assertSame($this->sat->toDateString(), $event->start_time->toDateString());
        $this->assertSame('21:00', $event->start_time->format('H:i'));
        $this->assertStringContainsString('✅', $this->lastBotText(self::A));

        $moved = $this->groupMessageWith('Sessione spostata');
        $this->assertNotNull($moved);
        $this->assertStringContainsString('cambio giorno diretto', $moved['text']);
    }

    public function test_sposta_to_a_full_day_leaves_a_pending_request_and_the_group_can_offer_a_swap(): void
    {
        $this->makeSession($this->gA, $this->thu, '21:00', '23:00', 'Sessione A');
        $evA = Event::where('title', 'Sessione A')->first();
        $this->makeSession($this->gB, $this->fri, '21:00', '23:00', 'Sessione B');

        $this->say(self::A, '/sposta');
        $this->pressData(self::A, 's:e:'.$evA->id);
        $this->assertContains('s:d:'.$this->fri->toDateString(), $this->lastCallbackData(self::A), 'I giorni pieni si propongono: la richiesta resta in attesa');
        $this->assertStringContainsString('pieno', collect($this->lastButtons(self::A))->firstWhere('callback_data', 's:d:'.$this->fri->toDateString())['text']);

        $this->pressData(self::A, 's:d:'.$this->fri->toDateString());
        $this->pressData(self::A, 's:ok');

        $this->assertStringContainsString('⏳', $this->lastBotText(self::A));
        $request = SessionSwapRequest::pending()->first();
        $this->assertNotNull($request);
        $this->assertSame($this->thu->toDateString(), $evA->fresh()->start_time->toDateString());

        $announcement = $this->groupMessageWith('Richiesta in attesa');
        $urls = collect($announcement['reply_markup']['inline_keyboard'])->flatten(1)->pluck('url')->filter()->all();
        $this->assertContains('https://t.me/cavalcalupi_bot?start=swap_'.$request->id, $urls);

        // Il responsabile del gruppo B preme «Offri scambio» e sceglie la sua sessione del venerdì.
        $evB = Event::where('title', 'Sessione B')->first();

        $this->say(self::B, '/start swap_'.$request->id);
        $this->assertContains('o:e:'.$evB->id, $this->lastCallbackData(self::B));

        $this->pressData(self::B, 'o:e:'.$evB->id);
        $this->assertStringContainsString('Confermi', $this->lastBotText(self::B));

        $this->pressData(self::B, 'o:ok');

        $this->assertStringContainsString('Scambio eseguito', $this->lastBotText(self::B));
        $this->assertSame($this->fri->toDateString(), $evA->fresh()->start_time->toDateString());
        $this->assertSame($this->thu->toDateString(), $evB->fresh()->start_time->toDateString());
        $this->assertSame(0, SessionSwapRequest::pending()->count());

        $swap = array_values(array_filter(array_column($this->groupMessages(), 'text'), fn ($t) => str_contains($t, 'Scambio tra gruppi')));
        $this->assertCount(1, $swap);
    }

    public function test_offer_swap_is_refused_to_who_has_no_session_to_offer_or_for_stale_requests(): void
    {
        $evA = $this->makeSession($this->gA, $this->thu);
        $this->makeSession($this->gB, $this->fri);
        $request = SessionSwapRequest::create([
            'event_id' => $evA->id, 'group_id' => $this->gA->id, 'requested_by' => $this->uA->id,
            'from_date' => $this->thu->toDateString(), 'target_date' => $this->fri->toDateString(),
            'status' => 'pending', 'pending_flag' => 1,
        ]);

        // Il gruppo che ha fatto la richiesta non può offrire sessioni proprie.
        $this->say(self::A, '/start swap_'.$request->id);
        $this->assertStringContainsString('non ne ho trovate', $this->lastBotText(self::A));

        $this->say(self::B, '/start swap_99999');
        $this->assertStringContainsString('non è più in attesa', $this->lastBotText(self::B));
    }

    public function test_sposta_refuses_the_sessions_of_other_groups(): void
    {
        $evB = $this->makeSession($this->gB, $this->thu);

        $this->say(self::A, '/sposta');
        $this->assertStringContainsString('Non ci sono sessioni future', $this->lastBotText(self::A));

        $this->say(self::A, '/sposta');
        $this->assertSame(0, TelegramConversation::count());

        // Anche forzando il callback a mano
        $evA = $this->makeSession($this->gA, $this->fri);
        $this->say(self::A, '/sposta');
        $this->pressData(self::A, 's:e:'.$evB->id);
        $this->assertTrue($this->lastAnswer()['show_alert']);
        $this->assertContains('s:e:'.$evA->id, $this->lastCallbackData(self::A));
    }

    // ---------------------------------------------------------------------------------------------
    // /annulla
    // ---------------------------------------------------------------------------------------------

    public function test_annulla_cancels_a_session_after_confirmation_and_the_group_can_propose_a_new_one(): void
    {
        $event = $this->makeSession($this->gA, $this->thu, '21:00', '23:00', 'Tomba');

        $this->say(self::A, '/annulla');
        $this->pressData(self::A, 'a:e:'.$event->id);
        $this->assertStringContainsString('Annullare la sessione', $this->lastBotText(self::A));
        $this->assertNotNull($event->fresh(), 'Prima della conferma non si annulla nulla');

        $this->pressData(self::A, 'a:ok');

        $this->assertNull(Event::find($event->id));
        $this->assertStringContainsString('✅ Sessione annullata', $this->lastBotText(self::A));

        $announcement = $this->groupMessageWith('Sessione annullata');
        $this->assertNotNull($announcement);
        $urls = collect($announcement['reply_markup']['inline_keyboard'])->flatten(1)->pluck('url')->filter()->all();
        $this->assertContains('https://t.me/cavalcalupi_bot?start=new_'.$this->thu->toDateString(), $urls);
    }

    public function test_annulla_lets_you_change_your_mind(): void
    {
        $event = $this->makeSession($this->gA, $this->thu);

        $this->say(self::A, '/annulla');
        $this->pressData(self::A, 'a:e:'.$event->id);
        $this->pressData(self::A, 'a:x');

        $this->assertNotNull(Event::find($event->id));
    }

    public function test_annulla_frees_the_spot_for_a_waiting_request(): void
    {
        $evA = $this->makeSession($this->gA, $this->thu, '21:00', '23:00', 'Sessione A');
        $evB = $this->makeSession($this->gB, $this->fri, '21:00', '23:00', 'Sessione B');
        SessionSwapRequest::create([
            'event_id' => $evA->id, 'group_id' => $this->gA->id, 'requested_by' => $this->uA->id,
            'from_date' => $this->thu->toDateString(), 'target_date' => $this->fri->toDateString(),
            'status' => 'pending', 'pending_flag' => 1,
        ]);

        $this->say(self::B, '/annulla');
        $this->pressData(self::B, 'a:e:'.$evB->id);
        $this->pressData(self::B, 'a:ok');

        $this->assertSame($this->fri->toDateString(), $evA->fresh()->start_time->toDateString());
        $moved = $this->groupMessageWith('si è liberato un posto');
        $this->assertNotNull($moved);
    }

    // ---------------------------------------------------------------------------------------------
    // /modifica
    // ---------------------------------------------------------------------------------------------

    public function test_modifica_changes_the_title_and_the_log_names_the_linked_user(): void
    {
        $event = $this->makeSession($this->gA, $this->thu, '21:00', '23:00', 'Vecchio titolo'); // creata da un altro utente
        $this->assertNotSame($this->uA->id, $event->created_by);

        $this->say(self::A, '/modifica');
        $this->pressData(self::A, 'm:e:'.$event->id);
        $this->pressData(self::A, 'm:f:title');
        $this->assertStringContainsString('nuovo titolo', $this->lastBotText(self::A));

        $this->say(self::A, 'Nuovo titolo');
        $this->assertStringContainsString('Confermi', $this->lastBotText(self::A));
        $this->assertSame('Vecchio titolo', $event->fresh()->title, 'Prima della conferma non si modifica nulla');

        $this->pressData(self::A, 'm:ok');

        $event->refresh();
        $this->assertSame('Nuovo titolo', $event->title);
        $this->assertSame($this->thu->toDateString(), $event->start_time->toDateString());

        $log = EventLog::where('event_id', $event->id)->where('action', 'updated')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame($this->uA->id, $log->user_id, 'L\'azione è attribuita all\'utente collegato, non al creatore della sessione');

        $this->assertNull($this->groupMessageWith('Nuovo titolo'), 'Una modifica di solo titolo non si comunica nel gruppo');
    }

    public function test_modifica_can_clear_the_description(): void
    {
        $event = $this->makeSession($this->gA, $this->thu);
        $event->update(['description' => 'Da togliere']);

        $this->say(self::A, '/modifica');
        $this->pressData(self::A, 'm:e:'.$event->id);
        $this->pressData(self::A, 'm:f:desc');
        $this->say(self::A, '-');
        $this->pressData(self::A, 'm:ok');

        $this->assertNull($event->fresh()->description);
    }

    public function test_modifica_validates_the_text_and_refuses_other_groups(): void
    {
        $evA = $this->makeSession($this->gA, $this->thu);
        $evB = $this->makeSession($this->gB, $this->fri);
        $titleBefore = $evA->title;

        $this->say(self::A, '/modifica');
        $this->pressData(self::A, 'm:e:'.$evB->id);
        $this->assertTrue($this->lastAnswer()['show_alert']);

        $this->pressData(self::A, 'm:e:'.$evA->id);
        $this->pressData(self::A, 'm:f:title');
        $this->say(self::A, str_repeat('x', 300));
        $this->assertStringContainsString('da 1 a 255', $this->lastBotText(self::A));
        $this->assertSame($titleBefore, $evA->fresh()->title);
    }

    // ---------------------------------------------------------------------------------------------
    // /richieste
    // ---------------------------------------------------------------------------------------------

    private function pendingRequest(): SessionSwapRequest
    {
        $evA = $this->makeSession($this->gA, $this->thu, '21:00', '23:00', 'Sessione A');
        $this->makeSession($this->gB, $this->fri, '21:00', '23:00', 'Sessione B');

        return SessionSwapRequest::create([
            'event_id' => $evA->id, 'group_id' => $this->gA->id, 'requested_by' => $this->uA->id,
            'from_date' => $this->thu->toDateString(), 'target_date' => $this->fri->toDateString(),
            'status' => 'pending', 'pending_flag' => 1,
        ]);
    }

    public function test_richieste_without_pending_requests(): void
    {
        $this->say(self::A, '/richieste');

        $this->assertStringContainsString('Nessuna richiesta', $this->lastBotText(self::A));
    }

    public function test_richieste_lets_the_requester_cancel_with_confirmation(): void
    {
        $request = $this->pendingRequest();

        $this->say(self::A, '/richieste');
        $this->assertStringContainsString('Gruppo A · Sessione A', $this->lastBotText(self::A));
        $this->assertContains('r:c:'.$request->id, $this->lastCallbackData(self::A));
        $this->assertNotContains('r:o:'.$request->id, $this->lastCallbackData(self::A), 'Il gruppo richiedente non offre scambi a sé stesso');

        $this->pressData(self::A, 'r:c:'.$request->id);
        $this->assertStringContainsString('Annullare la richiesta', $this->lastBotText(self::A));
        $this->assertSame('pending', $request->fresh()->status);

        $this->pressData(self::A, 'r:cy:'.$request->id);

        $this->assertSame('cancelled', $request->fresh()->status);
        $this->assertStringContainsString('Richiesta annullata', $this->lastBotText(self::A));
    }

    public function test_richieste_back_button_returns_to_the_list(): void
    {
        $request = $this->pendingRequest();

        $this->say(self::A, '/richieste');
        $this->pressData(self::A, 'r:c:'.$request->id);
        $this->pressData(self::A, 'r:x');

        $this->assertStringContainsString('Richieste di cambio giorno in attesa', $this->lastBotText(self::A));
        $this->assertSame('pending', $request->fresh()->status);
    }

    public function test_richieste_other_groups_can_offer_but_not_cancel(): void
    {
        $request = $this->pendingRequest();

        $this->say(self::B, '/richieste');

        $this->assertContains('r:o:'.$request->id, $this->lastCallbackData(self::B));
        $this->assertNotContains('r:c:'.$request->id, $this->lastCallbackData(self::B));

        // Anche forzando il callback a mano
        $this->pressData(self::B, 'r:cy:'.$request->id);
        $this->assertSame('pending', $request->fresh()->status);
    }

    public function test_richieste_offer_button_starts_the_swap_flow(): void
    {
        $request = $this->pendingRequest();
        $evB = Event::where('title', 'Sessione B')->first();

        $this->say(self::B, '/richieste');
        $this->pressData(self::B, 'r:o:'.$request->id);

        $this->assertContains('o:e:'.$evB->id, $this->lastCallbackData(self::B));
    }

    public function test_staff_can_cancel_any_request(): void
    {
        $request = $this->pendingRequest();
        $cd = $this->makeUser('CD');
        $this->linkTelegram($cd, 333);

        $this->say(333, '/richieste');
        $this->assertContains('r:c:'.$request->id, $this->lastCallbackData(333));

        $this->pressData(333, 'r:cy:'.$request->id);

        $this->assertSame('cancelled', $request->fresh()->status);
    }

    public function test_help_lists_the_new_commands_for_private_chats_only(): void
    {
        $this->say(self::A, '/aiuto');
        $private = $this->lastBotText(self::A);
        foreach (['/nuova', '/sposta', '/annulla', '/modifica', '/richieste', '/settimana'] as $command) {
            $this->assertStringContainsString($command, $private);
        }

        $this->webhook($this->groupMessage(self::A, '/aiuto'))->assertOk();
        $group = $this->lastBotText(-1001);
        $this->assertStringNotContainsString('/nuova', $group);
    }
}
