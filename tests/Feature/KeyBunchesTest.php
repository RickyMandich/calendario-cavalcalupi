<?php

namespace Tests\Feature;

use App\Models\KeyBunch;
use App\Models\User;
use App\Notifications\KeyBunchDelegated;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CreatesRooms;
use Tests\TestCase;

class KeyBunchesTest extends TestCase
{
    use CreatesRooms;
    use RefreshDatabase;

    private function makeBunch(User $owner, string $name = 'Mazzo portone'): KeyBunch
    {
        return KeyBunch::create(['name' => $name, 'owner_id' => $owner->id]);
    }

    private function delegatePayload(array $over = []): array
    {
        return array_merge(['reason' => 'Apre lui giovedì'], $over);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('key-bunches.index'))->assertRedirect(route('login'));
    }

    public function test_list_shows_owner_and_default_holder_to_any_logged_user(): void
    {
        $cd = $this->makeUser('CD', ['name' => 'Carla Direttivo']);
        $this->makeBunch($cd);
        $member = $this->makeUser();

        $bunch = KeyBunch::first();
        $this->assertFalse($bunch->isDelegated());
        $this->assertSame('Carla Direttivo', $bunch->holderLabel());

        $this->actingAs($member)->get(route('key-bunches.index'))
            ->assertOk()->assertSee('Mazzo portone')->assertSee('Carla Direttivo')->assertSee('Con il proprietario');
    }

    public function test_only_staff_adds_updates_and_deletes_bunches(): void
    {
        $cd = $this->makeUser('CD');
        $member = $this->makeUser();

        $this->actingAs($member)->post(route('key-bunches.store'), ['count' => 1, 'owner_id' => $cd->id])->assertForbidden();

        $this->actingAs($cd)->post(route('key-bunches.store'), ['count' => 1, 'owner_id' => $cd->id, 'notes' => 'Mazzo grande'])
            ->assertRedirect(route('key-bunches.index'));
        $bunch = KeyBunch::firstOrFail();
        $this->assertSame('Mazzo 1', $bunch->name);
        $this->assertSame($cd->id, $bunch->owner_id);
        $this->assertSame('created', $bunch->logs()->first()->action);

        $this->actingAs($member)->put(route('key-bunches.update', $bunch), ['name' => 'Y', 'owner_id' => $cd->id])->assertForbidden();
        $this->actingAs($member)->delete(route('key-bunches.destroy', $bunch))->assertForbidden();

        $this->actingAs($cd)->put(route('key-bunches.update', $bunch), ['name' => 'Mazzo portineria', 'owner_id' => $cd->id])->assertRedirect();
        $this->assertSame('Mazzo portineria', $bunch->fresh()->name);

        $this->actingAs($cd)->delete(route('key-bunches.destroy', $bunch))->assertRedirect();
        $this->assertSame(0, KeyBunch::count());
    }

    public function test_adding_several_bunches_at_once_numbers_them_progressively(): void
    {
        $cd = $this->makeUser('CD');

        $this->actingAs($cd)->post(route('key-bunches.store'), ['count' => 3, 'owner_id' => $cd->id])->assertRedirect();
        $this->assertSame(['Mazzo 1', 'Mazzo 2', 'Mazzo 3'], KeyBunch::orderBy('id')->pluck('name')->all());
        $this->assertSame(3, \App\Models\KeyBunchLog::where('action', 'created')->count());

        // Si prosegue dal numero più alto anche dopo un'eliminazione o con un nome personalizzato
        KeyBunch::where('name', 'Mazzo 2')->first()->delete();
        KeyBunch::where('name', 'Mazzo 1')->first()->update(['name' => 'Mazzo speciale']);
        $this->actingAs($cd)->post(route('key-bunches.store'), ['owner_id' => $cd->id])->assertRedirect();
        $this->assertTrue(KeyBunch::where('name', 'Mazzo 4')->exists());

        // Il numero di default è 1 e i limiti sono rispettati
        $this->actingAs($cd)->post(route('key-bunches.store'), ['count' => 0, 'owner_id' => $cd->id])->assertSessionHasErrors('count');
        $this->actingAs($cd)->post(route('key-bunches.store'), ['count' => 21, 'owner_id' => $cd->id])->assertSessionHasErrors('count');
    }

    public function test_owner_must_be_cd_or_admin_and_name_unique_on_rename(): void
    {
        $cd = $this->makeUser('CD');
        $admin = $this->makeUser('ADMIN');
        $member = $this->makeUser();

        $this->actingAs($cd)->post(route('key-bunches.store'), ['count' => 2, 'owner_id' => $member->id])->assertSessionHasErrors('owner_id');
        $this->assertSame(0, KeyBunch::count());

        $this->actingAs($cd)->post(route('key-bunches.store'), ['count' => 2, 'owner_id' => $admin->id])->assertRedirect();
        $second = KeyBunch::where('name', 'Mazzo 2')->firstOrFail();
        $this->actingAs($cd)->put(route('key-bunches.update', $second), ['name' => 'Mazzo 1', 'owner_id' => $cd->id])->assertSessionHasErrors('name');
        $this->actingAs($cd)->put(route('key-bunches.update', $second), ['name' => 'Mazzo 2', 'owner_id' => $member->id])->assertSessionHasErrors('owner_id');
    }

    public function test_changing_owner_is_logged(): void
    {
        $cd = $this->makeUser('CD', ['name' => 'Primo']);
        $cd2 = $this->makeUser('CD', ['name' => 'Secondo']);
        $bunch = $this->makeBunch($cd);

        $this->actingAs($cd)->put(route('key-bunches.update', $bunch), ['name' => $bunch->name, 'owner_id' => $cd2->id])->assertRedirect();

        $this->assertSame($cd2->id, $bunch->fresh()->owner_id);
        $log = $bunch->logs()->where('action', 'owner_changed')->firstOrFail();
        $this->assertSame('Primo', $log->from_label);
        $this->assertSame('Secondo', $log->to_label);
        $this->assertSame(0, $bunch->logs()->where('action', 'updated')->count());
    }

    public function test_owner_delegates_to_registered_user_and_to_external_person(): void
    {
        Notification::fake();
        $cd = $this->makeUser('CD');
        $friend = $this->makeUser();
        $bunch = $this->makeBunch($cd);

        $this->actingAs($cd)->post(route('key-bunches.delegate', $bunch), $this->delegatePayload([
            'holder_id' => $friend->id,
            'expected_return_on' => now()->addWeek()->toDateString(),
        ]))->assertRedirect(route('key-bunches.index'));

        $bunch->refresh();
        $this->assertTrue($bunch->isDelegated());
        $this->assertSame($friend->id, $bunch->holder_id);
        $this->assertSame($friend->name, $bunch->holderLabel());
        $this->assertSame('Apre lui giovedì', $bunch->delegation_reason);
        $this->assertNotNull($bunch->delegated_at);
        Notification::assertSentTo($friend, KeyBunchDelegated::class);

        // Riaffida a una persona esterna
        $this->actingAs($cd)->post(route('key-bunches.delegate', $bunch), $this->delegatePayload(['holder_name' => 'Mario Idraulico']))->assertRedirect();
        $bunch->refresh();
        $this->assertNull($bunch->holder_id);
        $this->assertSame('Mario Idraulico', $bunch->holder_name);
        $this->assertSame('Mario Idraulico', $bunch->holderLabel());
        $this->assertSame(2, $bunch->logs()->where('action', 'delegated')->count());
        Notification::assertSentToTimes($friend, KeyBunchDelegated::class, 1);
    }

    public function test_delegation_validation(): void
    {
        Notification::fake();
        $cd = $this->makeUser('CD');
        $friend = $this->makeUser();
        $bunch = $this->makeBunch($cd);

        // né utente né nome
        $this->actingAs($cd)->post(route('key-bunches.delegate', $bunch), $this->delegatePayload())->assertSessionHasErrors('holder_id');
        // entrambi
        $this->actingAs($cd)->post(route('key-bunches.delegate', $bunch), $this->delegatePayload(['holder_id' => $friend->id, 'holder_name' => 'Mario']))->assertSessionHasErrors('holder_id');
        // a se stesso (proprietario)
        $this->actingAs($cd)->post(route('key-bunches.delegate', $bunch), $this->delegatePayload(['holder_id' => $cd->id]))->assertSessionHasErrors('holder_id');
        // senza motivo
        $this->actingAs($cd)->post(route('key-bunches.delegate', $bunch), ['holder_id' => $friend->id])->assertSessionHasErrors('reason');
        // data nel passato
        $this->actingAs($cd)->post(route('key-bunches.delegate', $bunch), $this->delegatePayload(['holder_id' => $friend->id, 'expected_return_on' => now()->subDay()->toDateString()]))->assertSessionHasErrors('expected_return_on');

        $this->assertFalse($bunch->fresh()->isDelegated());
        Notification::assertNothingSent();
    }

    public function test_non_owner_member_cannot_delegate_but_another_cd_can(): void
    {
        Notification::fake();
        $owner = $this->makeUser('CD');
        $otherCd = $this->makeUser('CD');
        $member = $this->makeUser();
        $friend = $this->makeUser();
        $bunch = $this->makeBunch($owner);

        $this->actingAs($member)->post(route('key-bunches.delegate', $bunch), $this->delegatePayload(['holder_id' => $friend->id]))->assertForbidden();
        $this->assertFalse($bunch->fresh()->isDelegated());

        $this->actingAs($otherCd)->post(route('key-bunches.delegate', $bunch), $this->delegatePayload(['holder_id' => $friend->id]))->assertRedirect();
        $this->assertTrue($bunch->fresh()->isDelegated());
    }

    public function test_return_by_owner_holder_and_staff_but_not_third_party(): void
    {
        Notification::fake();
        $owner = $this->makeUser('CD');
        $staff = $this->makeUser('ADMIN');
        $holder = $this->makeUser();
        $third = $this->makeUser();
        $bunch = $this->makeBunch($owner);

        $delegate = fn () => $bunch->delegateTo($holder, null, 'Prestito', null, $owner);

        $delegate();
        $this->actingAs($third)->post(route('key-bunches.return', $bunch))->assertForbidden();
        $this->assertTrue($bunch->fresh()->isDelegated());

        $this->actingAs($holder)->post(route('key-bunches.return', $bunch))->assertRedirect();
        $this->assertFalse($bunch->fresh()->isDelegated());

        $delegate();
        $this->actingAs($owner)->post(route('key-bunches.return', $bunch))->assertRedirect();
        $this->assertFalse($bunch->fresh()->isDelegated());

        $delegate();
        $this->actingAs($staff)->post(route('key-bunches.return', $bunch))->assertRedirect();
        $bunch->refresh();
        $this->assertFalse($bunch->isDelegated());
        $this->assertNull($bunch->holder_id);
        $this->assertNull($bunch->delegation_reason);
        $this->assertNull($bunch->delegated_at);
        $this->assertNull($bunch->expected_return_on);
        $this->assertSame($owner->name, $bunch->holderLabel());

        // già con il proprietario
        $this->actingAs($owner)->post(route('key-bunches.return', $bunch))->assertSessionHasErrors('bunch');
    }

    public function test_history_has_one_row_per_action_with_names_in_plain_text(): void
    {
        Notification::fake();
        $owner = $this->makeUser('CD', ['name' => 'Olga Owner']);
        $holder = $this->makeUser('Membro', ['name' => 'Hugo Holder']);
        $bunch = $this->makeBunch($owner);
        $bunch->addLog('created', $owner, null, $owner->name);

        $bunch->delegateTo($holder, null, 'Prestito', null, $owner);
        $bunch->markReturned($holder);

        $actions = $bunch->logs()->reorder('id')->pluck('action')->all();
        $this->assertSame(['created', 'delegated', 'returned'], $actions);

        $delegated = $bunch->logs()->where('action', 'delegated')->first();
        $this->assertSame('Olga Owner', $delegated->from_label);
        $this->assertSame('Hugo Holder', $delegated->to_label);

        $holder->delete();
        $this->assertSame('Hugo Holder', $delegated->fresh()->to_label);
        $this->assertNull($bunch->logs()->where('action', 'returned')->first()->actor_id, 'chi ha agito è stato eliminato: resta solo il testo');
    }

    public function test_overdue_delegation_is_flagged(): void
    {
        $owner = $this->makeUser('CD');
        $holder = $this->makeUser();
        $bunch = $this->makeBunch($owner);

        $bunch->delegateTo($holder, null, 'Prestito', now()->subDays(3), $owner);
        $this->assertTrue($bunch->fresh()->isOverdue());

        $bunch->delegateTo($holder, null, 'Prestito', now()->addDay(), $owner);
        $this->assertFalse($bunch->fresh()->isOverdue());

        $bunch->delegateTo($holder, null, 'Prestito', now(), $owner);
        $this->assertFalse($bunch->fresh()->isOverdue(), 'restituzione prevista oggi: non ancora in ritardo');

        $bunch->delegateTo($holder, null, 'Prestito', now()->subDay(), $owner);
        $this->actingAs($holder)->get(route('key-bunches.index'))->assertSee('In ritardo');
    }

    public function test_key_owner_cannot_be_demoted_or_deleted(): void
    {
        $admin = $this->makeUser('ADMIN');
        $cd = $this->makeUser('CD');
        $this->makeBunch($cd);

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
        $bunch = $this->makeBunch($owner);
        $bunch->delegateTo($holder, null, 'Prestito', null, $owner);

        $this->actingAs($admin)->delete(route('admin.users.destroy', $holder))->assertRedirect();

        $bunch->refresh();
        $this->assertNull($bunch->holder_id);
        $this->assertFalse($bunch->isDelegated());
        $this->assertSame($owner->name, $bunch->holderLabel());
        $this->assertSame('returned', $bunch->logs()->first()->action);
    }

    public function test_notification_only_for_registered_holder(): void
    {
        Notification::fake();
        $owner = $this->makeUser('CD');
        $bunch = $this->makeBunch($owner);

        $this->actingAs($owner)->post(route('key-bunches.delegate', $bunch), $this->delegatePayload(['holder_name' => 'Persona esterna']))->assertRedirect();

        Notification::assertNothingSent();
    }

    public function test_staff_sees_management_forms_and_member_does_not(): void
    {
        $cd = $this->makeUser('CD');
        $member = $this->makeUser();
        $bunch = $this->makeBunch($cd);
        $bunch->delegateTo($member, null, 'Prestito', null, $cd);

        $this->actingAs($cd)->get(route('key-bunches.index'))
            ->assertOk()->assertSee('Aggiungi mazzi')->assertSee('Modifica mazzo')->assertSee('Storico')->assertSee('Segna come restituito');

        $this->actingAs($member)->get(route('key-bunches.index'))
            ->assertOk()->assertDontSee('Aggiungi mazzi')->assertDontSee('Modifica mazzo')->assertSee('Segna come restituito')->assertDontSee('Presta il mazzo');
    }

    public function test_menu_link_only_for_logged_users(): void
    {
        $user = $this->makeUser();

        $this->get(route('calendar.index'))->assertDontSee('Mazzi di chiavi');
        $this->actingAs($user)->get(route('calendar.index'))->assertSee('Mazzi di chiavi');
    }
}
