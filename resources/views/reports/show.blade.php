@extends('layouts.app', ['title' => $report->title])

@section('content')
<div class="max-w-3xl mx-auto space-y-6">
    <a href="{{ route('reports.index') }}" class="text-xs text-brand-700 hover:underline">&larr; Tutte le segnalazioni</a>

    <div class="panel p-5 sm:p-6 space-y-3">
        <div class="flex flex-wrap items-center gap-2">
            <span class="badge bg-brand-50 text-brand-800 border-brand-200">{{ $report->typeLabel() }}</span>
            <span class="badge {{ $report->statusBadgeClasses() }}">{{ $report->statusLabel() }}</span>
        </div>
        <h1 class="text-2xl font-extrabold text-brand-950 tracking-tight">{{ $report->title }}</h1>
        <p class="text-xs text-gray-500">
            di {{ $report->author->name ?? 'Utente eliminato' }} &bull; {{ $report->created_at->format('d/m/Y H:i') }}
            @if($report->isClosed() && $report->closed_at)
                &bull; chiusa il {{ $report->closed_at->format('d/m/Y H:i') }}
            @endif
        </p>
        <div class="text-sm whitespace-pre-line break-words">{{ $report->description }}</div>
        @if($report->page_url)
            <p class="text-xs text-gray-500 break-all">Pagina interessata: {{ $report->page_url }}</p>
        @endif
    </div>

    @if($devBrief)
        <div class="panel p-4 flex flex-wrap items-center gap-3">
            <button type="button" id="copy-brief" class="btn-secondary">📋 Copia per Claude</button>
            <span id="copy-brief-msg" class="text-xs text-gray-500" role="status">Copia dati, messaggi e compito in un unico testo da incollare in chat.</span>
            <textarea id="brief-text" class="sr-only" readonly tabindex="-1" aria-hidden="true">{{ $devBrief }}</textarea>
        </div>
    @endif

    @if($isStaff)
        <form method="POST" action="{{ route('reports.status', $report) }}" class="panel p-4 flex flex-wrap items-end gap-2">
            @csrf
            @method('PUT')
            <div>
                <label for="status" class="field-label">Stato</label>
                <select id="status" name="status" class="field">
                    @foreach(\App\Models\Report::STATUSES as $value => $label)
                        <option value="{{ $value }}" @selected($report->status === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="btn-secondary">Aggiorna stato</button>
        </form>
    @endif

    <div class="space-y-3">
        <h2 class="text-lg font-semibold text-brand-950">Messaggi</h2>
        @forelse($report->comments as $comment)
            @php $fromStaff = $comment->author?->isStaff(); @endphp
            <div class="panel p-4 rounded-2xl">
                <p class="text-xs text-gray-500 mb-1">
                    <span class="font-medium text-gray-700">{{ $comment->author->name ?? 'Utente eliminato' }}</span>
                    @if($fromStaff)
                        <span class="badge bg-amber-100 text-amber-800 border-amber-300 ml-1">CD</span>
                    @endif
                    &bull; {{ $comment->created_at->format('d/m/Y H:i') }}
                </p>
                <div class="text-sm whitespace-pre-line break-words">{{ $comment->body }}</div>
            </div>
        @empty
            <p class="text-sm text-gray-500">Nessun messaggio ancora.</p>
        @endforelse
    </div>

    @if($canComment)
        <form method="POST" action="{{ route('reports.comments.store', $report) }}" class="panel p-5 space-y-3">
            @csrf
            <label for="body" class="field-label">Scrivi un messaggio</label>
            <textarea id="body" name="body" rows="4" required maxlength="5000" class="field">{{ old('body') }}</textarea>
            <button type="submit" class="btn-primary">Invia</button>
        </form>
    @elseif($report->isClosed())
        <p class="text-xs text-gray-500">Questa segnalazione è chiusa. Per un nuovo problema apri una nuova segnalazione.</p>
    @endif
</div>
@endsection

@if($devBrief)
@push('scripts')
<script>
    document.getElementById('copy-brief').addEventListener('click', async () => {
        const area = document.getElementById('brief-text');
        const msg = document.getElementById('copy-brief-msg');
        try {
            await navigator.clipboard.writeText(area.value);
        } catch (e) {
            // Fallback per contesti senza Clipboard API (es. HTTP): selezione e copia classica.
            area.classList.remove('sr-only');
            area.select();
            document.execCommand('copy');
            area.classList.add('sr-only');
        }
        msg.textContent = 'Copiato! Incollalo in chat.';
    });
</script>
@endpush
@endif
