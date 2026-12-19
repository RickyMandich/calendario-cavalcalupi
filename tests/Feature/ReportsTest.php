<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\User;
use App\Notifications\ReportActivity;
use App\Notifications\ReportCreated;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CreatesRooms;
use Tests\TestCase;

class ReportsTest extends TestCase
{
    use CreatesRooms;
    use RefreshDatabase;

    private function payload(array $over = []): array
    {
        return array_merge([
            'type' => 'bug',
            'title' => 'Il calendario non si carica',
            'description' => 'Apro la pagina e resta bianca.',
        ], $over);
    }

    private function makeReport(User $author, array $attrs = []): Report
    {
        return Report::create(array_merge([
            'user_id' => $author->id,
            'type' => 'question',
            'title' => 'Come cambio giorno?',
            'description' => 'Non trovo il pulsante.',
            'status' => 'open',
        ], $attrs));
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('reports.index'))->assertRedirect(route('login'));
        $this->get(route('reports.create'))->assertRedirect(route('login'));
        $this->post(route('reports.store'), $this->payload())->assertRedirect(route('login'));
    }

    public function test_logged_user_even_unverified_creates_a_report(): void
    {
        Notification::fake();
        $user = $this->makeUser('Membro', ['email_verified_at' => null]);

        $response = $this->actingAs($user)->post(route('reports.store'), $this->payload());

        $report = Report::firstOrFail();
        $response->assertRedirect(route('reports.show', $report));
        $this->assertSame($user->id, $report->user_id);
        $this->assertSame('open', $report->status);
        $this->assertSame('bug', $report->type);
    }

    public function test_validation_rejects_bad_input(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->post(route('reports.store'), $this->payload(['type' => 'altro']))->assertSessionHasErrors('type');
        $this->actingAs($user)->post(route('reports.store'), $this->payload(['title' => '']))->assertSessionHasErrors('title');
        $this->actingAs($user)->post(route('reports.store'), $this->payload(['title' => str_repeat('a', 151)]))->assertSessionHasErrors('title');
        $this->actingAs($user)->post(route('reports.store'), $this->payload(['description' => '']))->assertSessionHasErrors('description');
        $this->assertSame(0, Report::count());
    }

    public function test_create_form_prefills_type_and_page(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get(route('reports.create', ['type' => 'feature', 'page' => 'http://x.test/calendar']))
            ->assertOk()
            ->assertSee('http://x.test/calendar');
    }

    public function test_member_sees_only_own_reports_and_staff_sees_all(): void
    {
        $a = $this->makeUser();
        $b = $this->makeUser();
        $cd = $this->makeUser('CD');
        $this->makeReport($a, ['title' => 'Segnalazione di A']);
        $this->makeReport($b, ['title' => 'Segnalazione di B']);

        $this->actingAs($a)->get(route('reports.index'))
            ->assertOk()->assertSee('Segnalazione di A')->assertDontSee('Segnalazione di B');

        $this->actingAs($cd)->get(route('reports.index'))
            ->assertOk()->assertSee('Segnalazione di A')->assertSee('Segnalazione di B');
    }

    public function test_staff_filters_by_status_and_type_and_defaults_to_active(): void
    {
        $a = $this->makeUser();
        $admin = $this->makeUser('ADMIN');
        $this->makeReport($a, ['title' => 'Aperta uno']);
        $this->makeReport($a, ['title' => 'Chiusa uno', 'status' => 'resolved']);
        $this->makeReport($a, ['title' => 'Idea uno', 'type' => 'feature']);

        $this->actingAs($admin)->get(route('reports.index'))
            ->assertSee('Aperta uno')->assertSee('Idea uno')->assertDontSee('Chiusa uno');

        $this->actingAs($admin)->get(route('reports.index', ['status' => 'resolved']))
            ->assertSee('Chiusa uno')->assertDontSee('Aperta uno');

        $this->actingAs($admin)->get(route('reports.index', ['status' => 'all', 'type' => 'feature']))
            ->assertSee('Idea uno')->assertDontSee('Aperta uno')->assertDontSee('Chiusa uno');
    }

    public function test_only_author_and_staff_can_open_a_report(): void
    {
        $a = $this->makeUser();
        $other = $this->makeUser();
        $cd = $this->makeUser('CD');
        $report = $this->makeReport($a);

        $this->actingAs($a)->get(route('reports.show', $report))->assertOk()->assertSee('Come cambio giorno?');
        $this->actingAs($cd)->get(route('reports.show', $report))->assertOk();
        $this->actingAs($other)->get(route('reports.show', $report))->assertForbidden();
    }

    public function test_comment_permissions(): void
    {
        Notification::fake();
        $a = $this->makeUser();
        $other = $this->makeUser();
        $cd = $this->makeUser('CD');
        $open = $this->makeReport($a);
        $closed = $this->makeReport($a, ['status' => 'resolved']);

        $this->actingAs($a)->post(route('reports.comments.store', $open), ['body' => 'Aggiungo un dettaglio'])->assertRedirect();
        $this->actingAs($cd)->post(route('reports.comments.store', $open), ['body' => 'Ti rispondo'])->assertRedirect();
        $this->assertSame(2, $open->comments()->count());

        $this->actingAs($other)->post(route('reports.comments.store', $open), ['body' => 'Intruso'])->assertForbidden();
        $this->actingAs($a)->post(route('reports.comments.store', $closed), ['body' => 'Dopo la chiusura'])->assertForbidden();
        $this->actingAs($cd)->post(route('reports.comments.store', $closed), ['body' => 'Il CD può ancora'])->assertRedirect();
        $this->assertSame(1, $closed->comments()->count());

        $this->actingAs($a)->post(route('reports.comments.store', $open), ['body' => ''])->assertSessionHasErrors('body');
    }

    public function test_only_staff_changes_status_and_closing_fields_follow(): void
    {
        Notification::fake();
        $a = $this->makeUser();
        $cd = $this->makeUser('CD');
        $report = $this->makeReport($a);

        $this->actingAs($a)->put(route('reports.status', $report), ['status' => 'resolved'])->assertForbidden();
        $this->assertSame('open', $report->fresh()->status);

        $this->actingAs($cd)->put(route('reports.status', $report), ['status' => 'resolved'])->assertRedirect();
        $report->refresh();
        $this->assertSame('resolved', $report->status);
        $this->assertNotNull($report->closed_at);
        $this->assertSame($cd->id, $report->closed_by);

        $this->actingAs($cd)->put(route('reports.status', $report), ['status' => 'in_progress'])->assertRedirect();
        $report->refresh();
        $this->assertSame('in_progress', $report->status);
        $this->assertNull($report->closed_at);
        $this->assertNull($report->closed_by);

        $this->actingAs($cd)->put(route('reports.status', $report), ['status' => 'boh'])->assertSessionHasErrors('status');
    }

    public function test_new_report_notifies_only_who_handles_it(): void
    {
        $author = $this->makeUser();
        $cd = $this->makeUser('CD');
        $admin = $this->makeUser('ADMIN');
        $unverifiedAdmin = $this->makeUser('ADMIN', ['email_verified_at' => null]);
        $member = $this->makeUser();

        // Tecnica (bug): solo gli Admin con email verificata
        Notification::fake();
        $this->actingAs($author)->post(route('reports.store'), $this->payload(['type' => 'bug']));
        Notification::assertSentTo($admin, ReportCreated::class);
        Notification::assertNotSentTo([$cd, $unverifiedAdmin, $member, $author], ReportCreated::class);

        // Domanda: anche il CD
        Notification::fake();
        $this->actingAs($author)->post(route('reports.store'), $this->payload(['type' => 'question']));
        Notification::assertSentTo([$cd, $admin], ReportCreated::class);
        Notification::assertNotSentTo([$unverifiedAdmin, $member, $author], ReportCreated::class);
    }

    public function test_cd_sees_only_questions_while_admin_sees_technical_ones_too(): void
    {
        $a = $this->makeUser();
        $cd = $this->makeUser('CD');
        $admin = $this->makeUser('ADMIN');
        $bug = $this->makeReport($a, ['type' => 'bug', 'title' => 'Bug tecnico']);
        $improvement = $this->makeReport($a, ['type' => 'improvement', 'title' => 'Scomodità tecnica']);
        $feature = $this->makeReport($a, ['type' => 'feature', 'title' => 'Idea tecnica']);
        $question = $this->makeReport($a, ['type' => 'question', 'title' => 'Domanda semplice']);

        $this->actingAs($cd)->get(route('reports.index', ['status' => 'all']))
            ->assertSee('Domanda semplice')->assertDontSee('Bug tecnico')->assertDontSee('Scomodità tecnica')->assertDontSee('Idea tecnica');
        foreach ([$bug, $improvement, $feature] as $r) {
            $this->actingAs($cd)->get(route('reports.show', $r))->assertForbidden();
            $this->actingAs($cd)->post(route('reports.comments.store', $r), ['body' => 'x'])->assertForbidden();
            $this->actingAs($cd)->put(route('reports.status', $r), ['status' => 'resolved'])->assertForbidden();
            $this->assertSame('open', $r->fresh()->status);
        }
        $this->actingAs($cd)->get(route('reports.show', $question))->assertOk();

        $this->actingAs($admin)->get(route('reports.index', ['status' => 'all']))
            ->assertSee('Domanda semplice')->assertSee('Bug tecnico')->assertSee('Scomodità tecnica')->assertSee('Idea tecnica');
        $this->actingAs($admin)->put(route('reports.status', $bug), ['status' => 'in_progress'])->assertRedirect();
    }

    public function test_cd_still_sees_and_answers_own_technical_report_and_admin_is_notified(): void
    {
        Notification::fake();
        $cd = $this->makeUser('CD');
        $admin = $this->makeUser('ADMIN');
        $otherCd = $this->makeUser('CD');
        $report = $this->makeReport($cd, ['type' => 'bug', 'title' => 'Bug del CD']);

        $this->actingAs($cd)->get(route('reports.index', ['status' => 'all']))->assertSee('Bug del CD');
        $this->actingAs($cd)->get(route('reports.show', $report))->assertOk()->assertDontSee('Aggiorna stato');
        $this->actingAs($otherCd)->get(route('reports.show', $report))->assertForbidden();

        $this->actingAs($cd)->post(route('reports.comments.store', $report), ['body' => 'Altro dettaglio'])->assertRedirect();
        Notification::assertSentTo($admin, ReportActivity::class);
        Notification::assertNotSentTo([$cd, $otherCd], ReportActivity::class);

        Notification::fake();
        $this->actingAs($admin)->put(route('reports.status', $report), ['status' => 'resolved'])->assertRedirect();
        Notification::assertSentTo($cd, ReportActivity::class);
    }

    public function test_staff_reply_notifies_author_and_author_reply_notifies_staff(): void
    {
        Notification::fake();
        $author = $this->makeUser();
        $cd = $this->makeUser('CD');
        $otherCd = $this->makeUser('CD');
        $report = $this->makeReport($author);

        $this->actingAs($cd)->post(route('reports.comments.store', $report), ['body' => 'Risposta del CD']);
        Notification::assertSentTo($author, ReportActivity::class, fn ($n) => $n->kind === ReportActivity::COMMENT);
        Notification::assertNotSentTo([$cd, $otherCd], ReportActivity::class);

        Notification::fake();
        $this->actingAs($author)->post(route('reports.comments.store', $report), ['body' => 'Grazie, un altro dettaglio']);
        Notification::assertSentTo([$cd, $otherCd], ReportActivity::class);
        Notification::assertNotSentTo($author, ReportActivity::class);
    }

    public function test_status_change_notifies_author_but_not_the_actor(): void
    {
        Notification::fake();
        $author = $this->makeUser();
        $cd = $this->makeUser('CD');
        $report = $this->makeReport($author);

        $this->actingAs($cd)->put(route('reports.status', $report), ['status' => 'in_progress']);

        Notification::assertSentTo($author, ReportActivity::class, fn ($n) => $n->kind === ReportActivity::STATUS);
        Notification::assertNotSentTo($cd, ReportActivity::class);

        Notification::fake();
        $this->actingAs($cd)->put(route('reports.status', $report), ['status' => 'in_progress']);
        Notification::assertNothingSent();
    }

    public function test_copy_for_claude_button_is_only_for_admins_on_technical_reports(): void
    {
        $author = $this->makeUser();
        $cd = $this->makeUser('CD');
        $admin = $this->makeUser('ADMIN');
        $bug = $this->makeReport($author, ['type' => 'bug', 'title' => 'Bug da copiare', 'page_url' => 'https://x.test/calendar']);
        $question = $this->makeReport($author, ['type' => 'question']);
        $cdOwn = $this->makeReport($cd, ['type' => 'feature']);

        foreach (['bug', 'improvement', 'feature'] as $type) {
            $r = $this->makeReport($author, ['type' => $type]);
            $this->actingAs($admin)->get(route('reports.show', $r))->assertOk()->assertSee('Copia per Claude');
        }

        $this->actingAs($admin)->get(route('reports.show', $question))->assertOk()->assertDontSee('Copia per Claude');
        $this->actingAs($cd)->get(route('reports.show', $question))->assertOk()->assertDontSee('Copia per Claude');
        $this->actingAs($cd)->get(route('reports.show', $cdOwn))->assertOk()->assertDontSee('Copia per Claude')->assertDontSee('brief-text');
        $this->actingAs($author)->get(route('reports.show', $bug))->assertOk()->assertDontSee('Copia per Claude')->assertDontSee('brief-text');
    }

    public function test_dev_brief_contains_everything_needed_in_a_compact_form(): void
    {
        $author = $this->makeUser('Membro', ['name' => 'Anna Autrice']);
        $cd = $this->makeUser('CD', ['name' => 'Carlo Direttivo']);
        $report = $this->makeReport($author, [
            'type' => 'bug', 'title' => 'Calendario bianco',
            'description' => "Apro la pagina e\nresta bianca.", 'page_url' => 'https://x.test/calendar',
        ]);
        $report->comments()->create(['user_id' => $cd->id, 'body' => "Succede anche a me\nda telefono"]);

        $brief = $report->fresh()->toDevBrief();

        $this->assertStringContainsString("# Segnalazione #{$report->id} [bug] Calendario bianco", $brief);
        $this->assertStringContainsString('Autore: Anna Autrice', $brief);
        $this->assertStringContainsString('Pagina: https://x.test/calendar', $brief);
        $this->assertStringContainsString("Apro la pagina e\nresta bianca.", $brief);
        $this->assertStringContainsString('- Carlo Direttivo (CD/Admin), ', $brief);
        $this->assertStringContainsString('Succede anche a me / da telefono', $brief);
        $this->assertStringContainsString('Trova la causa e correggi', $brief);
        $this->assertStringNotContainsString('Pagina:', $this->makeReport($author, ['type' => 'feature'])->toDevBrief());
    }

    public function test_deleting_the_author_keeps_the_report(): void
    {
        $author = $this->makeUser();
        $cd = $this->makeUser('CD');
        $report = $this->makeReport($author);
        $report->comments()->create(['user_id' => $author->id, 'body' => 'Messaggio']);

        $author->delete();

        $this->assertNull($report->fresh()->user_id);
        $this->actingAs($cd)->get(route('reports.show', $report))->assertOk()->assertSee('Utente eliminato');
    }

    public function test_menu_and_footer_links_only_for_logged_users(): void
    {
        $user = $this->makeUser();

        $this->get(route('calendar.index'))->assertDontSee('Segnalazioni')->assertDontSee('Segnala un problema');
        $this->actingAs($user)->get(route('calendar.index'))->assertSee('Segnalazioni')->assertSee('Segnala un problema');
    }
}
