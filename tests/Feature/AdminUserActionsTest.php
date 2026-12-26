<?php

namespace Tests\Feature;

use App\Models\TelegramLink;
use App\Models\User;
use App\Notifications\AccountInvitation;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Tests\Concerns\CreatesRooms;
use Tests\TestCase;

/**
 * Pagina Utenti: nuovo utente con invito, modifica, reimpostazione password, link ICS, Telegram.
 */
class AdminUserActionsTest extends TestCase
{
    use CreatesRooms;
    use RefreshDatabase;

    private function inviteUrl(User $user, string $token): string
    {
        return URL::temporarySignedRoute('invite.show', now()->addDays(7), ['token' => $token, 'email' => $user->email]);
    }

    private function passwords(User $user, string $token): array
    {
        return ['token' => $token, 'email' => $user->email, 'password' => 'nuovapassword', 'password_confirmation' => 'nuovapassword'];
    }

    public function test_staff_creates_a_user_who_receives_an_invitation(): void
    {
        Notification::fake();
        $cd = $this->makeUser('CD');

        $this->actingAs($cd)->get(route('admin.users.create'))->assertOk();
        $this->actingAs($cd)
            ->post(route('admin.users.store'), ['name' => 'Nuovo', 'email' => 'nuovo@example.com'])
            ->assertRedirect(route('admin.users.index'));

        $user = User::where('email', 'nuovo@example.com')->firstOrFail();
        $this->assertTrue($user->hasRole('Membro'));
        $this->assertFalse($user->hasVerifiedEmail());
        $this->assertNotNull($user->invited_at);
        Notification::assertSentTo($user, AccountInvitation::class);

        // «Reinvia mail» rimanda l'invito, non la verifica
        $this->actingAs($cd)->post(route('admin.users.verification', $user))->assertRedirect();
        Notification::assertSentToTimes($user, AccountInvitation::class, 2);
        Notification::assertNotSentTo($user, VerifyEmail::class);
    }

    public function test_the_invitation_link_sets_the_password_and_confirms_the_email(): void
    {
        $user = $this->makeUser('Membro', ['email_verified_at' => null]);
        $user->forceFill(['invited_at' => now()])->save();
        $token = Password::broker('invites')->createToken($user);
        $url = $this->inviteUrl($user, $token);

        $this->travel(2)->days();

        $this->get($url)->assertOk()->assertSee('Attiva il tuo account');
        $this->post($url, $this->passwords($user, $token))->assertRedirect(route('login'));

        $user = $user->fresh();
        $this->assertTrue(Hash::check('nuovapassword', $user->password));
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertNull($user->invited_at);
    }

    public function test_an_unsigned_invitation_is_rejected_and_an_old_token_does_not_work_as_reset(): void
    {
        $user = $this->makeUser();
        $token = Password::broker('invites')->createToken($user);

        $this->get(route('invite.show', ['token' => $token, 'email' => $user->email]))->assertForbidden();

        $this->travel(2)->hours();
        $this->post(route('password.update'), $this->passwords($user, $token))->assertSessionHasErrors('email');
        $this->assertFalse(Hash::check('nuovapassword', $user->fresh()->password));
    }

    public function test_staff_sends_a_reset_link_that_works(): void
    {
        Notification::fake();
        $admin = $this->makeUser('ADMIN');
        $target = $this->makeUser();

        $this->actingAs($admin)->post(route('admin.users.password-reset', $target))->assertSessionHasNoErrors();

        $token = null;
        Notification::assertSentTo($target, ResetPassword::class, function (ResetPassword $n) use (&$token) {
            $token = $n->token;

            return true;
        });

        auth()->logout();
        $this->get(route('password.reset', ['token' => $token, 'email' => $target->email]))->assertOk();
        $this->post(route('password.update'), $this->passwords($target, $token))->assertRedirect(route('login'));
        $this->assertTrue(Hash::check('nuovapassword', $target->fresh()->password));
    }

    public function test_forgot_password_sends_the_link_without_revealing_who_is_registered(): void
    {
        Notification::fake();
        $user = $this->makeUser();

        $this->get(route('login'))->assertSee('Password dimenticata?');
        $this->get(route('password.request'))->assertOk();

        $this->post(route('password.email'), ['email' => $user->email])->assertSessionHas('success');
        Notification::assertSentTo($user, ResetPassword::class);
        $message = session('success');

        $this->post(route('password.email'), ['email' => 'sconosciuto@example.com'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', $message);
        Notification::assertCount(1);
    }

    public function test_changing_the_email_restarts_the_verification(): void
    {
        Notification::fake();
        $admin = $this->makeUser('ADMIN');
        $target = $this->makeUser('CD');

        $this->actingAs($admin)->get(route('admin.users.edit', $target))->assertOk();
        $this->actingAs($admin)
            ->put(route('admin.users.update', $target), ['name' => 'Nome Nuovo', 'email' => 'cambiata@example.com'])
            ->assertRedirect(route('admin.users.index'));

        $target = $target->fresh();
        $this->assertSame('Nome Nuovo', $target->name);
        $this->assertSame('cambiata@example.com', $target->email);
        $this->assertFalse($target->hasVerifiedEmail());
        $this->assertTrue($target->hasRole('CD'));
        Notification::assertSentTo($target, VerifyEmail::class);
    }

    public function test_changing_only_the_name_keeps_the_verification_and_taken_emails_are_refused(): void
    {
        Notification::fake();
        $admin = $this->makeUser('ADMIN');
        $target = $this->makeUser();

        $this->actingAs($admin)
            ->put(route('admin.users.update', $target), ['name' => 'Altro', 'email' => $target->email]);
        $this->assertTrue($target->fresh()->hasVerifiedEmail());
        Notification::assertNothingSent();

        $this->actingAs($admin)
            ->put(route('admin.users.update', $target), ['name' => 'Altro', 'email' => $admin->email])
            ->assertSessionHasErrors('email');
    }

    public function test_staff_regenerates_the_ics_token_and_unlinks_telegram(): void
    {
        $admin = $this->makeUser('ADMIN');
        $target = $this->makeUser();
        $old = $target->ics_token;
        TelegramLink::create(['user_id' => $target->id, 'telegram_user_id' => 12345, 'telegram_username' => 'tizio']);

        $this->actingAs($admin)->get(route('admin.users.index'))->assertSee('Scollega Telegram');

        $this->actingAs($admin)->post(route('admin.users.ics-token', $target))->assertRedirect();
        $this->assertNotSame($old, $target->fresh()->ics_token);

        $this->actingAs($admin)->delete(route('admin.users.telegram.unlink', $target))->assertRedirect();
        $this->assertNull(TelegramLink::where('user_id', $target->id)->first());
    }

    public function test_members_cannot_use_the_staff_actions(): void
    {
        $member = $this->makeUser();
        $target = $this->makeUser();

        $this->actingAs($member)->get(route('admin.users.create'))->assertForbidden();
        $this->actingAs($member)->post(route('admin.users.store'), ['name' => 'X', 'email' => 'x@example.com'])->assertForbidden();
        $this->actingAs($member)->put(route('admin.users.update', $target), ['name' => 'X', 'email' => 'x@example.com'])->assertForbidden();
        $this->actingAs($member)->post(route('admin.users.password-reset', $target))->assertForbidden();
        $this->actingAs($member)->post(route('admin.users.ics-token', $target))->assertForbidden();
        $this->actingAs($member)->delete(route('admin.users.telegram.unlink', $target))->assertForbidden();
    }

    public function test_calendar_links_keep_mode_and_date(): void
    {
        $this->get('/calendar?mode=mese&date=2027-03-01')
            ->assertOk()
            ->assertSee('view=list&amp;mode=mese&amp;date=2027-03-01', false);
    }
}
