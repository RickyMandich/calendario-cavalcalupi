<?php

namespace App\Http\Controllers;

use App\Models\Report;
use App\Models\User;
use App\Notifications\ReportActivity;
use App\Notifications\ReportCreated;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ReportController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $isStaff = Gate::allows('manage-reports');

        $filters = [
            'status' => $request->query('status', $isStaff ? 'active' : 'all'),
            'type' => $request->query('type', 'all'),
        ];

        $query = Report::with('author')->withCount('comments')->latest();

        // Admin: tutte; CD: le proprie e le non tecniche; Membro: le proprie
        if (! $user->hasRole('ADMIN')) {
            $query->where(fn ($q) => $q->where('user_id', $user->id)->orWhere(fn ($h) => $h->handledBy($user)));
        }

        if ($filters['status'] === 'active') {
            $query->active();
        } elseif (array_key_exists($filters['status'], Report::STATUSES)) {
            $query->where('status', $filters['status']);
        } else {
            $filters['status'] = 'all';
        }

        if (array_key_exists($filters['type'], Report::TYPES)) {
            $query->where('type', $filters['type']);
        } else {
            $filters['type'] = 'all';
        }

        return view('reports.index', [
            'reports' => $query->get(),
            'filters' => $filters,
            'isStaff' => $isStaff,
        ]);
    }

    public function create(Request $request): View
    {
        $type = $request->query('type');

        return view('reports.create', [
            'selectedType' => array_key_exists((string) $type, Report::TYPES) ? $type : 'bug',
            'page' => mb_substr((string) $request->query('page', ''), 0, 500),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(Report::TYPES))],
            'title' => ['required', 'string', 'max:150'],
            'description' => ['required', 'string', 'max:5000'],
            'page_url' => ['nullable', 'string', 'max:500'],
        ]);

        $report = Report::create($data + ['user_id' => $request->user()->id, 'status' => 'open']);

        Notification::send($report->handlers()->reject(fn (User $u) => $u->id === $report->user_id), new ReportCreated($report->load('author')));

        return redirect()->route('reports.show', $report)->with('success', 'Segnalazione inviata: il CD la leggerà e ti risponderà qui.');
    }

    public function show(Report $report): View
    {
        Gate::authorize('view-report', $report);

        $report->load(['author', 'comments.author']);

        return view('reports.show', [
            'report' => $report,
            'isStaff' => Gate::allows('handle-report', $report),
            'canComment' => Gate::allows('comment-report', $report),
            'devBrief' => Gate::allows('copy-report-brief', $report) ? $report->toDevBrief() : null,
        ]);
    }

    public function storeComment(Request $request, Report $report): RedirectResponse
    {
        Gate::authorize('comment-report', $report);

        $data = $request->validate(['body' => ['required', 'string', 'max:5000']]);

        $user = $request->user();
        $report->comments()->create(['user_id' => $user->id, 'body' => $data['body']]);

        $this->notifyOthers($report, $user, new ReportActivity($report, ReportActivity::COMMENT, $data['body']));

        return redirect()->route('reports.show', $report)->with('success', 'Messaggio inviato.');
    }

    public function updateStatus(Request $request, Report $report): RedirectResponse
    {
        Gate::authorize('handle-report', $report);

        $data = $request->validate(['status' => ['required', Rule::in(array_keys(Report::STATUSES))]]);

        if ($data['status'] === $report->status) {
            return redirect()->route('reports.show', $report);
        }

        $user = $request->user();
        $report->changeStatus($data['status'], $user);

        $this->notifyOthers($report, $user, new ReportActivity($report, ReportActivity::STATUS));

        return redirect()->route('reports.show', $report)->with('success', 'Stato aggiornato: '.$report->statusLabel().'.');
    }

    /**
     * Se scrive l'autore avvisa chi gestisce la segnalazione, altrimenti avvisa l'autore; mai chi ha agito.
     */
    private function notifyOthers(Report $report, User $actor, ReportActivity $notification): void
    {
        $recipients = $report->user_id === $actor->id
            ? $report->handlers()
            : collect([$report->author])->filter();

        Notification::send($recipients->reject(fn (User $u) => $u->id === $actor->id), $notification);
    }
}
