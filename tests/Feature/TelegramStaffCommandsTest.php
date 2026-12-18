<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Group;
use App\Models\TelegramConversation;
use App\Models\TelegramLink;
use App\Models\User;
use App\Notifications\Channels\TelegramChannel;
use App\Notifications\SessionMoved;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\Concerns\CreatesRooms;
use Tests\Concerns\FakesTelegram;
use Tests\TestCase;

/**
 * Fase C del bot: /assemblea, /evento, /profilo, assemblee ed eventi in /annulla e preferenza di canale
 * delle notifiche personali.
 */
class TelegramStaffCommandsTest extends TestCase
{
    use CreatesRooms;
    use FakesTelegram;
    use RefreshDatabase;

    private const STAFF = 333;
    private const MEMBER = 444;

    private User $cd;
    private User $member;
    private $sat;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createRoom(1, [4, 5, 6]);
        $this->sat = $this->nextWeekday(6);

        $this->enableTelegram();
        $this->setTopic(-1001, 77);

        $this->cd = $this->makeUser('CD');
        $this->member = $this->makeUser('Membro');
        $this->linkTelegram($this->cd, self::STAFF);
        $this->linkTelegram($this->member, self::MEMBER);
    }

    /** Percorre /assemblea o /evento fino al riepilogo ($code: «e» assemblea, «v» evento). */
    private function fillStaffEvent(string $command, string $code, string $title): void
    {
        $this->say(self::STAFF, $command);
        $this->pressData(self::STAFF, $code.':d:'.$this->sat->toDateString());
        $this->say(self::STAFF, '15:00-18:00');
        $this->say(self::STAFF, $title);
    }

    public function test_staff_creates_an_assembly(): void
    {
        $this->fillStaffEvent('/assemblea', 'e', 'Assemblea straordinaria');
        $this->assertStringContainsString('Confermi', $this->lastBotText(self::STAFF));
        $this->assertSame(0, Event::count());

        $this->pressData(self::STAFF, 'e:ok');

        $event = Event::first();
        $this->assertSame('assembly', $event->type);
        $this->assertNull($event->group_id);
        $this->assertSame($this->cd->id, $event->created_by);
        $this->assertSame('15:00', $event->start_time->format('H:i'));
        $this->assertStringContainsString('Assemblea creata', $this->lastBotText(self::STAFF));
        $this->assertSame(0, TelegramConversation::count());
    }

    public function test_staff_creates_an_association_event(): void
    {
        $this->fillStaffEvent('/evento', 'v', 'Cena sociale');
        $this->pressData(self::STAFF, 'v:ok');

        $this->assertSame('association_event', Event::first()->type);
        $this->assertStringContainsString('Evento creato', $this->lastBotText(self::STAFF));
    }

    public function test_an_association_event_cannot_overlap_an_assembly(): void
    {
        $this->makeEvent('assembly', $this->sat, '15:00', '18:00', 'Assemblea');

        $this->fillStaffEvent('/evento', 'v', 'Cena sociale');
        $this->pressData(self::STAFF, 'v:ok');

        $this->assertSame(1, Event::count());
        $this->assertStringContainsString('assemblea', $this->lastBotText(self::STAFF));
    }

    public function test_members_cannot_create_assemblies_or_events(): void
    {
        $this->say(self::MEMBER, '/assemblea');
        $this->assertStringContainsString('Solo il CD', $this->lastBotText(self::MEMBER));

        $this->say(self::MEMBER, '/evento');
        $this->assertStringContainsString('Solo il CD', $this->lastBotText(self::MEMBER));

        $this->assertSame(0, TelegramConversation::count());
    }

    public function test_staff_can_cancel_an_assembly(): void
    {
        $assembly = $this->makeEvent('assembly', $this->sat, '15:00', '18:00', 'Assemblea');

        $this->say(self::STAFF, '/annulla');
        $this->pressData(self::STAFF, 'a:e:'.$assembly->id);
        $this->pressData(self::STAFF, 'a:ok');

        $this->assertSame(0, Event::count());
    }

    public function test_profile_buttons_depend_on_the_role(): void
    {
        URL::forceRootUrl('https://calendario.example.test');
        URL::forceScheme('https');

        $this->say(self::MEMBER, '/profilo');
        $this->assertSame(['Il mio profilo', 'Segnalazioni', 'Chiavi dell\'associazione'], array_column($this->lastButtons(self::MEMBER), 'text'));

        $this->say(self::STAFF, '/profilo');
        $labels = array_column($this->lastButtons(self::STAFF), 'text');
        $this->assertContains('Segnalazioni', $labels);
        $this->assertContains('Chiavi dell\'associazione', $labels);
        $this->assertContains('Gruppi e membri', $labels);
        $this->assertContains('Importa da Excel', $labels);
        $this->assertNotContains('Log', $labels);

        $this->linkTelegram($this->makeUser('ADMIN'), 555);
        $this->say(555, '/profilo');
        $this->assertContains('Log', array_column($this->lastButtons(555), 'text'));
    }

    public function test_notification_channel_follows_the_preference(): void
    {
        $link = $this->member->telegramLink()->first();

        $this->assertSame(['mail', TelegramChannel::class], TelegramLink::channelsFor($this->member->fresh()));

        $link->update(['notification_channel' => 'telegram']);
        $this->assertSame([TelegramChannel::class], TelegramLink::channelsFor($this->member->fresh()));

        $link->update(['notification_channel' => 'mail']);
        $this->assertSame(['mail'], TelegramLink::channelsFor($this->member->fresh()));

        $this->assertSame(['mail'], TelegramLink::channelsFor($this->makeUser()));
    }

    public function test_the_preference_is_saved_from_the_profile(): void
    {
        $this->actingAs($this->member)
            ->put(route('profile.telegram.channel'), ['notification_channel' => 'telegram'])
            ->assertRedirect();

        $this->assertSame('telegram', $this->member->telegramLink()->first()->notification_channel);

        $this->actingAs($this->member->fresh())
            ->put(route('profile.telegram.channel'), ['notification_channel' => 'sms'])
            ->assertSessionHasErrors('notification_channel');
    }

    public function test_a_personal_notification_reaches_the_private_chat(): void
    {
        $this->member->telegramLink()->first()->update(['notification_channel' => 'telegram']);
        $group = Group::create(['name' => 'Gruppo A', 'is_active' => true]);
        $event = $this->makeSession($group, $this->sat);
        $this->fakeTelegram(); // azzera le chiamate registrate

        $this->member->fresh()->notify(new SessionMoved($event, $event->start_time->copy()->subDay(), $event->start_time));

        $this->assertStringContainsString('Cambio giorno eseguito', $this->lastBotText(self::MEMBER));
    }
}
