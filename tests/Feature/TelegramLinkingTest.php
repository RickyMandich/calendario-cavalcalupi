<?php

namespace Tests\Feature;

use App\Models\TelegramLink;
use App\Models\TelegramLinkToken;
use App\Models\User;
use App\Services\Telegram\TelegramLinker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesRooms;
use Tests\Concerns\FakesTelegram;
use Tests\TestCase;

/**
 * Collegamento account sito <-> Telegram: dal bot (link monouso nel browser) e dal Profilo del sito.
 */
class TelegramLinkingTest extends TestCase
{
    use CreatesRooms;
    use FakesTelegram;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableTelegram();
    }

    /** Il bot crea il token per l'utente Telegram $tgId e restituisce il valore in chiaro. */
    private function requestLinkToken(int $tgId = 555): string
    {
        $this->webhook($this->privateMessage($tgId, '/collega'))->assertOk();

        $calls = $this->telegramCalls('sendMessage');

        return $this->extractLinkToken(end($calls)['text']);
    }

    public function test_collega_creates_a_single_use_token_stored_only_as_hash(): void
    {
        $raw = $this->requestLinkToken(555);

        $this->assertDatabaseHas('telegram_link_tokens', ['token_hash' => hash('sha256', $raw), 'telegram_user_id' => 555]);
        $this->assertDatabaseMissing('telegram_link_tokens', ['token_hash' => $raw]);

        $token = TelegramLinkToken::first();
        $this->assertNull($token->used_at);
        $this->assertTrue($token->expires_at->between(now()->addMinutes(9), now()->addMinutes(11)));
    }

    public function test_a_new_collega_replaces_the_previous_unused_token(): void
    {
        $first = $this->requestLinkToken(555);
        $second = $this->requestLinkToken(555);

        $this->assertSame(1, TelegramLinkToken::count());
        $this->assertNull(app(TelegramLinker::class)->findUsable($first));
        $this->assertNotNull(app(TelegramLinker::class)->findUsable($second));
    }

    public function test_already_linked_user_is_told_so_instead_of_getting_a_link(): void
    {
        $user = $this->makeUser('Membro', ['name' => 'Mario Rossi']);
        $this->linkTelegram($user, 555);

        $this->webhook($this->privateMessage(555, '/collega'))->assertOk();

        $this->assertAnyTextContains('già collegato come <b>Mario Rossi</b>');
        $this->assertSame(0, TelegramLinkToken::count());
    }

    public function test_guest_sees_login_and_register_and_the_page_is_remembered_for_after_login(): void
    {
        $raw = $this->requestLinkToken(555);

        $this->get(route('telegram.link.show', $raw))
            ->assertOk()
            ->assertSee('Accedi')
            ->assertSee('Registrati')
            ->assertSessionHas('url.intended', route('telegram.link.show', $raw));
    }

    public function test_login_returns_to_the_link_page(): void
    {
        $raw = $this->requestLinkToken(555);
        $user = $this->makeUser('Membro', ['password' => 'segreta-123']);

        $this->withSession(['url.intended' => route('telegram.link.show', $raw)])
            ->post(route('login.submit'), ['email' => $user->email, 'password' => 'segreta-123'])
            ->assertRedirect(route('telegram.link.show', $raw));
    }

    public function test_registration_returns_to_the_link_page(): void
    {
        $raw = $this->requestLinkToken(555);

        $this->withSession(['url.intended' => route('telegram.link.show', $raw)])
            ->post(route('register.submit'), [
                'name' => 'Nuovo Utente',
                'email' => 'nuovo@example.test',
                'password' => 'segreta-123',
                'password_confirmation' => 'segreta-123',
            ])
            ->assertRedirect(route('telegram.link.show', $raw));

        $this->assertNotNull(User::where('email', 'nuovo@example.test')->first());
    }

    public function test_registration_without_a_link_still_goes_to_the_calendar(): void
    {
        $this->post(route('register.submit'), [
            'name' => 'Nuovo Utente',
            'email' => 'nuovo@example.test',
            'password' => 'segreta-123',
            'password_confirmation' => 'segreta-123',
        ])->assertRedirect(route('calendar.index'));
    }

    public function test_logged_in_user_confirms_and_the_bot_greets_them(): void
    {
        $raw = $this->requestLinkToken(555);
        $user = $this->makeUser('Membro', ['name' => 'Mario Rossi']);

        $this->actingAs($user)->get(route('telegram.link.show', $raw))
            ->assertOk()
            ->assertSee('Mario Rossi')
            ->assertSee('Sì, collega');

        $this->actingAs($user)->post(route('telegram.link.confirm', $raw))
            ->assertRedirect(route('profile.edit'));

        $this->assertDatabaseHas('telegram_links', ['user_id' => $user->id, 'telegram_user_id' => 555]);
        $this->assertNotNull(TelegramLinkToken::first()->used_at);

        $greeting = collect($this->telegramCalls('sendMessage'))->last();
        $this->assertSame(555, $greeting['chat_id']);
        $this->assertStringContainsString('Collegato come <b>Mario Rossi</b>', $greeting['text']);
    }

    public function test_user_with_unverified_email_can_link_too(): void
    {
        $raw = $this->requestLinkToken(555);
        $user = $this->makeUser('Membro');
        $user->forceFill(['email_verified_at' => null])->save();

        $this->actingAs($user)->post(route('telegram.link.confirm', $raw))->assertRedirect(route('profile.edit'));

        $this->assertDatabaseHas('telegram_links', ['user_id' => $user->id]);
    }

    public function test_a_token_cannot_be_used_twice(): void
    {
        $raw = $this->requestLinkToken(555);
        $first = $this->makeUser();
        $second = $this->makeUser();

        $this->actingAs($first)->post(route('telegram.link.confirm', $raw));
        $this->actingAs($second)->post(route('telegram.link.confirm', $raw))
            ->assertRedirect(route('telegram.link.show', $raw));

        $this->assertSame(1, TelegramLink::count());
        $this->actingAs($second)->get(route('telegram.link.show', $raw))->assertSee('non è valido');
    }

    public function test_an_expired_token_is_invalid(): void
    {
        $raw = $this->requestLinkToken(555);
        TelegramLinkToken::query()->update(['expires_at' => now()->subMinute()]);

        $this->get(route('telegram.link.show', $raw))->assertOk()->assertSee('non è valido');

        $this->actingAs($this->makeUser())->post(route('telegram.link.confirm', $raw));
        $this->assertSame(0, TelegramLink::count());
    }

    public function test_an_unknown_token_is_invalid(): void
    {
        $this->get(route('telegram.link.show', str_repeat('a', 40)))->assertOk()->assertSee('non è valido');
    }

    public function test_telegram_account_already_linked_to_another_user_is_refused(): void
    {
        $owner = $this->makeUser();
        $this->linkTelegram($owner, 555);
        $raw = app(TelegramLinker::class)->createBotToken(555, 'tester');

        $other = $this->makeUser();
        $this->actingAs($other)->post(route('telegram.link.confirm', $raw))
            ->assertRedirect(route('telegram.link.show', $raw))
            ->assertSessionHasErrors('telegram');

        $this->assertSame(1, TelegramLink::count());
        $this->assertSame($owner->id, TelegramLink::first()->user_id);
    }

    public function test_site_account_already_linked_to_another_telegram_is_refused(): void
    {
        $user = $this->makeUser();
        $this->linkTelegram($user, 111);
        $raw = app(TelegramLinker::class)->createBotToken(555, 'tester');

        $this->actingAs($user)->post(route('telegram.link.confirm', $raw))
            ->assertSessionHasErrors('telegram');

        $this->assertSame(1, TelegramLink::count());
        $this->assertSame(111, TelegramLink::first()->telegram_user_id);
    }

    public function test_linking_from_the_profile_opens_the_bot_and_start_completes_it(): void
    {
        $user = $this->makeUser('Membro', ['name' => 'Mario Rossi']);

        $response = $this->actingAs($user)->post(route('profile.telegram.link'));
        $response->assertRedirectContains('https://t.me/cavalcalupi_bot?start=link_');

        $raw = substr((string) $response->headers->get('Location'), strlen('https://t.me/cavalcalupi_bot?start=link_'));
        $this->assertDatabaseHas('telegram_link_tokens', ['token_hash' => hash('sha256', $raw), 'user_id' => $user->id]);

        $this->webhook($this->privateMessage(777, '/start link_'.$raw, 'mario'))->assertOk();

        $this->assertDatabaseHas('telegram_links', ['user_id' => $user->id, 'telegram_user_id' => 777, 'telegram_username' => 'mario']);
        $this->assertAnyTextContains('Collegato come <b>Mario Rossi</b>');
    }

    public function test_start_with_an_invalid_or_site_less_token_does_not_link(): void
    {
        $this->webhook($this->privateMessage(777, '/start link_'.str_repeat('b', 40)))->assertOk();
        $this->assertAnyTextContains('non è valido');

        // Un token nato dal bot (non dal sito) non si può completare con /start.
        $botToken = app(TelegramLinker::class)->createBotToken(777, null);
        $this->webhook($this->privateMessage(777, '/start link_'.$botToken))->assertOk();

        $this->assertSame(0, TelegramLink::count());
    }

    public function test_linking_from_the_profile_requires_a_configured_bot_and_no_existing_link(): void
    {
        $user = $this->makeUser();

        config(['services.telegram.bot_username' => null]);
        $this->actingAs($user)->post(route('profile.telegram.link'))->assertSessionHasErrors('telegram');

        config(['services.telegram.bot_username' => 'cavalcalupi_bot']);
        $this->linkTelegram($user, 555);
        $this->actingAs($user)->post(route('profile.telegram.link'))->assertSessionHasErrors('telegram');
    }

    public function test_profile_shows_link_status(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get(route('profile.edit'))->assertOk()->assertSee('Collega Telegram');

        $this->linkTelegram($user, 555, 'mario');
        // fresh(): lo stesso oggetto ha in cache la relazione telegramLink (vuota) della richiesta precedente
        $this->actingAs($user->fresh())->get(route('profile.edit'))->assertOk()->assertSee('@mario')->assertSee('Scollega Telegram');
    }

    public function test_unlinking_from_the_profile(): void
    {
        $user = $this->makeUser();
        $this->linkTelegram($user, 555);

        $this->actingAs($user)->delete(route('profile.telegram.unlink'))->assertRedirect();

        $this->assertSame(0, TelegramLink::count());
    }

    public function test_unlinking_from_the_bot_asks_for_confirmation_first(): void
    {
        $user = $this->makeUser();
        $this->linkTelegram($user, 555);

        $this->webhook($this->privateMessage(555, '/scollega'))->assertOk();
        $this->assertSame(1, TelegramLink::count());

        $buttons = collect($this->telegramCalls('sendMessage'))->last()['reply_markup']['inline_keyboard'][0];
        $this->assertSame(['unlink:yes', 'unlink:no'], array_column($buttons, 'callback_data'));

        $this->webhook($this->callbackQuery(555, 'unlink:no', 555))->assertOk();
        $this->assertSame(1, TelegramLink::count());

        $this->webhook($this->callbackQuery(555, 'unlink:yes', 555))->assertOk();
        $this->assertSame(0, TelegramLink::count());
        $this->assertCount(2, $this->telegramCalls('editMessageText'));
    }

    public function test_deleting_the_user_removes_the_link(): void
    {
        $user = $this->makeUser();
        $this->linkTelegram($user, 555);

        $user->delete();

        $this->assertSame(0, TelegramLink::count());
    }

    public function test_start_greets_linked_and_unlinked_users_differently(): void
    {
        $user = $this->makeUser('Membro', ['name' => 'Mario Rossi']);
        $this->linkTelegram($user, 555);

        $this->webhook($this->privateMessage(555, '/start'))->assertOk();
        $this->assertAnyTextContains('Ciao <b>Mario Rossi</b>');

        $this->webhook($this->privateMessage(999, '/start'))->assertOk();
        $this->assertAnyTextContains('/collega');
    }
}
