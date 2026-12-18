@extends('layouts.app', ['title' => 'Chiavi'])

@section('content')
@php $me = auth()->user(); @endphp
<div class="space-y-6">
    <div>
        <h1 class="text-3xl font-extrabold text-brand-950 tracking-tight">Chiavi dell'associazione</h1>
        <p class="text-xs text-gray-500 mt-1 max-w-2xl">
            Ogni chiave ha un <strong>proprietario</strong> (del CD) e un <strong>possessore</strong>. Di norma la chiave sta con il proprietario;
            se la presta per un po' a qualcun altro lo segna qui, e quando torna la segna come restituita.
        </p>
    </div>

    @if($keys->isEmpty())
        <div class="panel p-8 rounded-3xl text-center text-sm text-gray-500">Nessuna chiave registrata.</div>
    @endif

    <div class="grid gap-4 md:grid-cols-2">
        @foreach($keys as $key)
            @php
                $delegated = $key->isDelegated();
                $overdue = $key->isOverdue();
                $canDelegate = $me->can('delegate-key', $key);
                $canReturn = $delegated && $me->can('return-key', $key);
            @endphp
            <div class="panel p-5 rounded-2xl space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-lg font-semibold text-brand-950">🔑 {{ $key->name }}</h2>
                    @if($overdue)
                        <span class="badge bg-rose-100 text-rose-800 border-rose-300">In ritardo</span>
                    @elseif($delegated)
                        <span class="badge bg-amber-100 text-amber-800 border-amber-300">Prestata</span>
                    @else
                        <span class="badge bg-brand-100 text-brand-800 border-brand-300">Con il proprietario</span>
                    @endif
                </div>

                <dl class="text-sm grid grid-cols-[auto_1fr] gap-x-3 gap-y-1">
                    <dt class="text-gray-500">Proprietario</dt>
                    <dd class="font-medium">{{ $key->ownerLabel() }}</dd>
                    <dt class="text-gray-500">Ce l'ha</dt>
                    <dd class="font-medium">{{ $key->holderLabel() }}@if($delegated && ! $key->holder_id) <span class="text-xs text-gray-500">(esterno)</span>@endif</dd>
                    @if($delegated)
                        <dt class="text-gray-500">Motivo</dt>
                        <dd>{{ $key->delegation_reason }}</dd>
                        <dt class="text-gray-500">Dal</dt>
                        <dd>{{ $key->delegated_at?->format('d/m/Y') }}</dd>
                        @if($key->expected_return_on)
                            <dt class="text-gray-500">Da restituire entro</dt>
                            <dd class="{{ $overdue ? 'text-rose-600 font-semibold' : '' }}">{{ $key->expected_return_on->format('d/m/Y') }}</dd>
                        @endif
                    @endif
                </dl>

                @if($key->notes)
                    <p class="text-xs text-gray-500 whitespace-pre-line">{{ $key->notes }}</p>
                @endif

                @if($canReturn)
                    <form method="POST" action="{{ route('keys.return', $key) }}" onsubmit="return confirm('Segnare la chiave come restituita a {{ $key->ownerLabel() }}?')">
                        @csrf
                        <button type="submit" class="btn-secondary">Segna come restituita</button>
                    </form>
                @endif

                @if($canDelegate)
                    <details class="rounded-xl border border-brand-200 p-3">
                        <summary class="cursor-pointer text-sm font-medium">{{ $delegated ? 'Affida a un\'altra persona' : 'Presta la chiave' }}</summary>
                        <form method="POST" action="{{ route('keys.delegate', $key) }}" class="space-y-3 mt-3">
                            @csrf
                            <div>
                                <label class="field-label" for="holder_id_{{ $key->id }}">Utente registrato</label>
                                <select id="holder_id_{{ $key->id }}" name="holder_id" class="field">
                                    <option value="">—</option>
                                    @foreach($people as $person)
                                        @continue($person->id === $key->owner_id)
                                        <option value="{{ $person->id }}">{{ $person->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="field-label" for="holder_name_{{ $key->id }}">oppure persona esterna (nome)</label>
                                <input type="text" id="holder_name_{{ $key->id }}" name="holder_name" maxlength="100" class="field">
                            </div>
                            <div>
                                <label class="field-label" for="reason_{{ $key->id }}">Motivo</label>
                                <input type="text" id="reason_{{ $key->id }}" name="reason" maxlength="255" required class="field" placeholder="Es. apre lui la sede giovedì">
                            </div>
                            <div>
                                <label class="field-label" for="return_{{ $key->id }}">Restituzione prevista (facoltativa)</label>
                                <input type="date" id="return_{{ $key->id }}" name="expected_return_on" min="{{ now()->toDateString() }}" class="field">
                            </div>
                            <button type="submit" class="btn-primary">Conferma prestito</button>
                        </form>
                    </details>
                @endif

                @if($key->logs->isNotEmpty())
                    <details class="text-xs">
                        <summary class="cursor-pointer text-gray-500">Storico ({{ $key->logs->count() }})</summary>
                        <ul class="mt-2 space-y-1">
                            @foreach($key->logs as $log)
                                <li>
                                    <span class="font-mono text-gray-500">{{ $log->created_at->format('d/m/Y H:i') }}</span>
                                    <strong>{{ $log->actionLabel() }}</strong>
                                    @if($log->from_label || $log->to_label)
                                        {{ $log->from_label }}{{ $log->from_label && $log->to_label ? ' → ' : '' }}{{ $log->to_label }}
                                    @endif
                                    @if($log->note) <span class="text-gray-500">({{ $log->note }})</span> @endif
                                    <span class="text-gray-500">— {{ $log->actor->name ?? 'Utente eliminato' }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </details>
                @endif

                @if($canManage)
                    <details class="rounded-xl border border-brand-200 p-3">
                        <summary class="cursor-pointer text-sm font-medium">Modifica chiave</summary>
                        <form method="POST" action="{{ route('keys.update', $key) }}" class="space-y-3 mt-3">
                            @csrf
                            @method('PUT')
                            <div>
                                <label class="field-label" for="name_{{ $key->id }}">Nome</label>
                                <input type="text" id="name_{{ $key->id }}" name="name" value="{{ $key->name }}" required maxlength="100" class="field">
                            </div>
                            <div>
                                <label class="field-label" for="owner_{{ $key->id }}">Proprietario (CD)</label>
                                <select id="owner_{{ $key->id }}" name="owner_id" class="field" required>
                                    @foreach($owners as $owner)
                                        <option value="{{ $owner->id }}" @selected($owner->id === $key->owner_id)>{{ $owner->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="field-label" for="notes_{{ $key->id }}">Note</label>
                                <input type="text" id="notes_{{ $key->id }}" name="notes" value="{{ $key->notes }}" maxlength="500" class="field">
                            </div>
                            <button type="submit" class="btn-primary">Salva</button>
                        </form>
                        <form method="POST" action="{{ route('keys.destroy', $key) }}" class="mt-3" onsubmit="return confirm('Eliminare la chiave «{{ $key->name }}» e il suo storico?')">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn-secondary text-rose-700">Elimina chiave</button>
                        </form>
                    </details>
                @endif
            </div>
        @endforeach
    </div>

    @if($canManage)
        <div class="panel p-5 sm:p-6 max-w-xl">
            <h2 class="text-lg font-semibold text-brand-950 mb-3">Nuova chiave</h2>
            <form method="POST" action="{{ route('keys.store') }}" class="space-y-3">
                @csrf
                <div>
                    <label class="field-label" for="new_name">Nome</label>
                    <input type="text" id="new_name" name="name" value="{{ old('name') }}" required maxlength="100" class="field" placeholder="Es. Chiave portone">
                </div>
                <div>
                    <label class="field-label" for="new_owner">Proprietario (CD)</label>
                    <select id="new_owner" name="owner_id" class="field" required>
                        @foreach($owners as $owner)
                            <option value="{{ $owner->id }}" @selected((int) old('owner_id', $me->id) === $owner->id)>{{ $owner->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="field-label" for="new_notes">Note (facoltative)</label>
                    <input type="text" id="new_notes" name="notes" value="{{ old('notes') }}" maxlength="500" class="field">
                </div>
                <button type="submit" class="btn-primary">Aggiungi chiave</button>
            </form>
        </div>
    @endif
</div>
@endsection
