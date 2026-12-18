<?php

namespace Tests\Feature;

use App\Models\AssociationKey;
use App\Models\User;
use App\Notifications\KeyDelegated;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CreatesRooms;
use Tests\TestCase;

class AssociationKeysTest extends TestCase
{
    use CreatesRooms;
    use RefreshDatabase;

    private function makeKey(User $owner, string $name = 'Chiave portone'): AssociationKey
    {
        return AssociationKey::create(['name' => $name, 'owner_id' => $owner->id]);
    }

    private function delegatePayload(array $over = []): array
    {
        return array_merge(['reason' => 'Apre lui giovedì'], $over);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('keys.index'))->assertRedirect(route('login'));
    }

    public function test_list_shows_owner_and_default_holder_to_any_logged_user(): void
    {
        $cd = $this->makeUser('CD', ['name' => 'Carla Direttivo']);
        $this->makeKey($cd);
        $member = $this->makeUser();

        $key = AssociationKey::first();
        $this->assertFalse($key->isDelegated());
        $this->assertSame('Carla Direttivo', $key->holderLabel());

        $this->actingAs($member)->get(route('keys.index'))
            ->assertOk()->assertSee('Chiave portone')->assertSee('Carla Direttivo')->assertSee('Con il proprietario');
    }

    public function test_only_staff_creates_updates_and_deletes_keys(): void
    {
        $cd = $this->makeUser('CD');
        $member = $this->makeUser();

        $this->actingAs($member)->post(route('keys.store'), ['name' => 'X', 'owner_id' => $cd->id])->assertForbidden();

        $this->actingAs($cd)->post(route('keys.store'), ['name' => 'Chiave sede', 'owner_id' => $cd->id, 'notes' => 'Mazzo grande'])
            ->assertRedirect(route('keys.index'));
        $key = AssociationKey::firstOrFail();
        $this->assertSame($cd->id, $key->owner_id);
        $this->assertSame('created', $key->logs()->first()->action);

        $this->actingAs($member)->put(route('keys.update', $key), ['name' => 'Y', 'owner_id' => $cd->id])->assertForbidden();
        $this->actingAs($member)->delete(route('keys.destroy', $key))->assertForbidden();

        $this->actingAs($cd)->put(route('keys.update', $key), ['name' => 'Chiave sede nuova', 'owner_id' => $cd->id])->assertRedirect();
        $this->assertSame('Chiave sede nuova', $key->fresh()->name);

        $this->actingAs($cd)->delete(route('keys.destroy', $key))->assertRedirect();
        $this->assertSame(0, AssociationKey::count());
    }

    public function test_owner_must_be_cd_or_admin_and_name_unique(): void
    {
        $cd = $this->makeUser('CD');
        $admin = $this->makeUser('ADMIN');
        $member = $this->makeUser();

        $this->actingAs($cd)->post(route('keys.store'), ['name' => 'K1', 'owner_id' => $member->id])->assertSessionHasErrors('owner_id');
        $this->assertSame(0, AssociationKey::count());

        $this->actingAs($cd)->post(route('keys.store'), ['name' => 'K1', 'owner_id' => $admin->id])->assertRedirect();
        $this->actingAs($cd)->post(route('keys.store'), ['name' => 'K1', 'owner_id' => $cd->id])->assertSessionHasErrors('name');
        $this->assertSame(1, AssociationKey::count());
    }

    public function test_changing_owner_is_logged(): void
    {
        $cd = $this->makeUser('CD', ['name' => 'Primo']);
        $cd2 = $this->makeUser('CD', ['name' => 'Secondo']);
        $key = $this->makeKey($cd);

        $this->actingAs($cd)->put(route('keys.update', $key), ['name' => $key->name, 'owner_id' => $cd2->id])->assertRedirect();

        $this->assertSame($cd2->id, $key->fresh()->owner_id);
        $log = $key->logs()->where('action', 'owner_changed')->firstOrFail();
        $this->assertSame('Primo', $log->from_label);
        $this->assertSame('Secondo', $log->to_label);
        $this->assertSame(0, $key->logs()->where('action', 'updated')->count());
    }

    public function test_owner_delegates_to_registered_user_and_to_external_person(): void
    {
        Notification::fake();
        $cd = $this->makeUser('CD');
        $friend = $this->makeUser();
        $key = $this->makeKey($cd);

        $this->actingAs($cd)->post(route('keys.delegate', $key), $this->delegatePayload([
            'holder_id' => $friend->id,
            'expected_return_on' => now()->addWeek()->toDateString(),
        ]))->assertRedirect(route('keys.index'));

        $key->refresh();
        $this->assertTrue($key->isDelegated());
        $this->assertSame($friend->id, $key->holder_id);
        $this->assertSame($friend->name, $key->holderLabel());
        $this->assertSame('Apre lui giovedì', $key->delegation_reason);
        $this->assertNotNull($key->delegated_at);
        Notification::assertSentTo($friend, KeyDelegated::class);

        // Riaffida a una persona esterna
        $this->actingAs($cd)->post(route('keys.delegate', $key), $this->delegatePayload(['holder_name' => 'Mario Idraulico']))->assertRedirect();
        $key->refresh();
        $this->assertNull($key->holder_id);
        $this->assertSame('Mario Idraulico', $key->holder_name);
        $this->assertSame('Mario Idraulico', $key->holderLabel());
        $this->assertSame(2, $key->logs()->where('action', 'delegated')->count());
        Notification::assertSentToTimes($friend, KeyDelegated::class, 1);
    }

    public function test_delegation_validation(): void
    {
        Notification::fake();
        $cd = $this->makeUser('CD');
        $friend = $this->makeUser();
        $key = $this->makeKey($cd);

        // né utente né nome
        $this->actingAs($cd)->post(route('keys.delegate', $key), $this->delegatePayload())->assertSessionHasErrors('holder_id');
        // entrambi
        $this->actingAs($cd)->post(route('keys.delegate', $key), $this->delegatePayload(['holder_id' => $friend->id, 'holder_name' => 'Mario']))->assertSessionHasErrors('holder_id');
        // a se stesso (proprietario)
        $this->actingAs($cd)->post(route('keys.delegate', $key), $this->delegatePayload(['holder_id' => $cd->id]))->assertSessionHasErrors('holder_id');
        // senza motivo
        $this->actingAs($cd)->post(route('keys.delegate', $key), ['holder_id' => $friend->id])->assertSessionHasErrors('reason');
        // data nel passato
        $this->actingAs($cd)->post(route('keys.delegate', $key), $this->delegatePayload(['holder_id' => $friend->id, 'expected_return_on' => now()->subDay()->toDateString()]))->assertSessionHasErrors('expected_return_on');

        $this->assertFalse($key->fresh()->isDelegated());
        Notification::assertNothingSent();
    }

    public function test_non_owner_member_cannot_delegate_but_another_cd_can(): void
    {
        Notification::fake();
        $owner = $this->makeUser('CD');
        $otherCd = $this->makeUser('CD');
        $member = $this->makeUser();
        $friend = $this->makeUser();
        $key = $this->makeKey($owner);

        $this->actingAs($member)->post(route('keys.delegate', $key), $this->delegatePayload(['holder_id' => $friend->id]))->assertForbidden();
        $this->assertFalse($key->fresh()->isDelegated());

        $this->actingAs($otherCd)->post(route('keys.delegate', $key), $this->delegatePayload(['holder_id' => $friend->id]))->assertRedirect();
        $this->assertTrue($key->fresh()->isDelegated());
    }

    public function test_return_by_owner_holder_and_staff_but_not_third_party(): void
    {
        Notification::fake();
        $owner = $this->makeUser('CD');
        $staff = $this->makeUser('ADMIN');
        $holder = $this->makeUser();
        $third = $this->makeUser();
        $key = $this->makeKey($owner);

        $delegate = fn () => $key->delegateTo($holder, null, 'Prestito', null, $owner);

        $delegate();
        $this->actingAs($third)->post(route('keys.return', $key))->assertForbidden();
        $this->assertTrue($key->fresh()->isDelegated());

        $this->actingAs($holder)->post(route('keys.return', $key))->assertRedirect();
        $this->assertFalse($key->fresh()->isDelegated());

        $delegate();
        $this->actingAs($owner)->post(route('keys.return', $key))->assertRedirect();
        $this->assertFalse($key->fresh()->isDelegated());

        $delegate();
        $this->actingAs($staff)->post(route('keys.return', $key))->assertRedirect();
        $key->refresh();
        $this->assertFalse($key->isDelegated());
        $this->assertNull($key->holder_id);
        $this->assertNull($key->delegation_reason);
        $this->assertNull($key->delegated_at);
        $this->assertNull($key->expected_return_on);
        $this->assertSame($owner->name, $key->holderLabel());

        // già con il proprietario
        $this->actingAs($owner)->post(route('keys.return', $key))->assertSessionHasErrors('key');
    }

    public function test_history_has_one_row_per_action_with_names_in_plain_text(): void
    {
        Notification::fake();
        $owner = $this->makeUser('CD', ['name' => 'Olga Owner']);
        $holder = $this->makeUser('Membro', ['name' => 'Hugo Holder']);
        $key = $this->makeKey($owner);
        $key->addLog('created', $owner, null, $owner->name);

        $key->delegateTo($holder, null, 'Prestito', null, $owner);
        $key->markReturned($holder);

        $actions = $key->logs()->reorder('id')->pluck('action')->all();
        $this->assertSame(['created', 'delegated', 'returned'], $actions);

        $delegated = $key->logs()->where('action', 'delegated')->first();
        $this->assertSame('Olga Owner', $delegated->from_label);
        $this->assertSame('Hugo Holder', $delegated->to_label);

        $holder->delete();
        $this->assertSame('Hugo Holder', $delegated->fresh()->to_label);
        $this->assertNull($key->logs()->where('action', 'returned')->first()->actor_id, 'chi ha agito è stato eliminato: resta solo il testo');
    }

    public function test_overdue_delegation_is_flagged(): void
    {
        $owner = $this->makeUser('CD');
        $holder = $this->makeUser();
        $key = $this->makeKey($owner);

        $key->delegateTo($holder, null, 'Prestito', now()->subDays(3), $owner);
        $this->assertTrue($key->fresh()->isOverdue());

        $key->delegateTo($holder, null, 'Prestito', now()->addDay(), $owner);
        $this->assertFalse($key->fresh()->isOverdue());

        $key->delegateTo($holder, null, 'Prestito', now(), $owner);
        $this->assertFalse($key->fresh()->isOverdue(), 'restituzione prevista oggi: non ancora in ritardo');

        $key->delegateTo($holder, null, 'Prestito', now()->subDay(), $owner);
        $this->actingAs($holder)->get(route('keys.index'))->assertSee('In ritardo');
    }

    public function test_key_owner_cannot_be_demoted_or_deleted(): void
    {
        $admin = $this->makeUser('ADMIN');
        $cd = $this->makeUser('CD');
        $this->makeKey($cd);

        $this->actingAs($admin)->put(route('admin.users.role', $cd), ['role' => 'Membro'])->assertSessionHasErrors('role');
        $this->assertTrue($cd->fresh()->hasRole('CD'));

        $this->actingAs($admin)->delete(route('admin.users.destroy', $cd))->assertSessionHasErrors('user');
        $this->assertNotNull($cd->fresh());

        // Da CD ad ADMIN invece si può: resta nel CD
        $this->actingAs($admin)->put(route('admin.users.role', $cd), ['role' => 'ADMIN'])->assertRedirect();
        $this->assertTrue($cd->fresh()->hasRole('ADMIN'));
    }

    public function test_deleting_a_holder_returns_the_key_to_the_owner(): void
    {
        Notification::fake();
        $admin = $this->makeUser('ADMIN');
        $owner = $this->makeUser('CD');
        $holder = $this->makeUser();
        $key = $this->makeKey($owner);
        $key->delegateTo($holder, null, 'Prestito', null, $owner);

        $this->actingAs($admin)->delete(route('admin.users.destroy', $holder))->assertRedirect();

        $key->refresh();
        $this->assertNull($key->holder_id);
        $this->assertFalse($key->isDelegated());
        $this->assertSame($owner->name, $key->holderLabel());
        $this->assertSame('returned', $key->logs()->first()->action);
    }

    public function test_notification_only_for_registered_holder(): void
    {
        Notification::fake();
        $owner = $this->makeUser('CD');
        $key = $this->makeKey($owner);

        $this->actingAs($owner)->post(route('keys.delegate', $key), $this->delegatePayload(['holder_name' => 'Persona esterna']))->assertRedirect();

        Notification::assertNothingSent();
    }

    public function test_staff_sees_management_forms_and_member_does_not(): void
    {
        $cd = $this->makeUser('CD');
        $member = $this->makeUser();
        $key = $this->makeKey($cd);
        $key->delegateTo($member, null, 'Prestito', null, $cd);

        $this->actingAs($cd)->get(route('keys.index'))
            ->assertOk()->assertSee('Nuova chiave')->assertSee('Modifica chiave')->assertSee('Storico')->assertSee('Segna come restituita');

        $this->actingAs($member)->get(route('keys.index'))
            ->assertOk()->assertDontSee('Nuova chiave')->assertDontSee('Modifica chiave')->assertSee('Segna come restituita')->assertDontSee('Presta la chiave');
    }

    public function test_menu_link_only_for_logged_users(): void
    {
        $user = $this->makeUser();

        $this->get(route('calendar.index'))->assertDontSee('Chiavi');
        $this->actingAs($user)->get(route('calendar.index'))->assertSee('Chiavi');
    }
}
