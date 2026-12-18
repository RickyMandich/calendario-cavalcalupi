@extends('layouts.app', ['title' => 'Segnalazioni'])

@section('content')
<div class="space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="text-3xl font-extrabold text-brand-950 tracking-tight">Segnalazioni</h1>
            <p class="text-xs text-gray-500 mt-1 max-w-2xl">
                @if($isStaff)
                    Tutte le segnalazioni degli utenti. Rispondi dal dettaglio e cambia lo stato: chi ha scritto riceve un avviso.
                @else
                    Un problema, una funzione scomoda, un'idea o una domanda su come funziona il sito? Scrivilo al CD: trovi qui le tue segnalazioni e le risposte.
                @endif
            </p>
        </div>
        <a href="{{ route('reports.create') }}" class="btn-primary">Nuova segnalazione</a>
    </div>

    <form method="GET" action="{{ route('reports.index') }}" class="flex flex-wrap items-end gap-2">
        <div>
            <label for="status" class="field-label">Stato</label>
            <select id="status" name="status" class="field">
                <option value="all" @selected($filters['status'] === 'all')>Tutti</option>
                <option value="active" @selected($filters['status'] === 'active')>Da seguire (aperte e in lavorazione)</option>
                @foreach(\App\Models\Report::STATUSES as $value => $label)
                    <option value="{{ $value }}" @selected($filters['status'] === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="type" class="field-label">Tipo</label>
            <select id="type" name="type" class="field">
                <option value="all" @selected($filters['type'] === 'all')>Tutti</option>
                @foreach(\App\Models\Report::TYPES as $value => $label)
                    <option value="{{ $value }}" @selected($filters['type'] === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <button type="submit" class="btn-secondary">Filtra</button>
    </form>

    @if($reports->isEmpty())
        <div class="panel p-8 rounded-3xl text-center text-sm text-gray-500">
            Nessuna segnalazione{{ $filters['status'] !== 'all' || $filters['type'] !== 'all' ? ' con questi filtri' : '' }}.
        </div>
    @else
        <div class="space-y-3">
            @foreach($reports as $report)
                <a href="{{ route('reports.show', $report) }}" class="panel block p-4 sm:p-5 rounded-2xl hover:border-brand-400 transition-colors">
                    <div class="flex flex-wrap items-center gap-2 mb-1">
                        <span class="badge bg-brand-50 text-brand-800 border-brand-200">{{ $report->typeLabel() }}</span>
                        <span class="badge {{ $report->statusBadgeClasses() }}">{{ $report->statusLabel() }}</span>
                    </div>
                    <h2 class="text-base font-semibold text-brand-950">{{ $report->title }}</h2>
                    <p class="text-xs text-gray-500 mt-1">
                        @if($isStaff)
                            di {{ $report->author->name ?? 'Utente eliminato' }} &bull;
                        @endif
                        {{ $report->created_at->format('d/m/Y H:i') }}
                        &bull; {{ $report->comments_count }} {{ $report->comments_count === 1 ? 'messaggio' : 'messaggi' }}
                    </p>
                </a>
            @endforeach
        </div>
    @endif
</div>
@endsection
