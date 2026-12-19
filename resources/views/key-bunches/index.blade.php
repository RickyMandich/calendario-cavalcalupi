@extends('layouts.app', ['title' => 'Mazzi di chiavi'])

@section('content')
@php $me = auth()->user(); @endphp
<div class="space-y-6">
    <div>
        <h1 class="text-3xl font-extrabold text-brand-950 tracking-tight">Mazzi di chiavi della sede</h1>
        <p class="text-xs text-gray-500 mt-1 max-w-2xl">
            I mazzi di chiavi sono tutti uguali. Ognuno ha un <strong>proprietario</strong> (del CD) e un <strong>possessore</strong>. Di norma il mazzo sta con il proprietario;
            se lo presta per un po' a qualcun altro lo segna qui, e quando torna lo segna come restituito.
        </p>
    </div>

    @if($bunches->isEmpty())
        <div class="panel p-8 rounded-3xl text-center text-sm text-gray-500">Nessun mazzo registrato.</div>
    @endif

    <div class="grid gap-4 md:grid-cols-2">
        @foreach($bunches as $bunch)
            @php
                $delegated = $bunch->isDelegated();
                $overdue = $bunch->isOverdue();
                $canDelegate = $me->can('delegate-key-bunch', $bunch);
                $canReturn = $delegated && $me->can('return-key-bunch', $bunch);
            @endphp
            <div class="panel p-5 rounded-2xl space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-lg font-semibold text-brand-950">🔑 {{ $bunch->name }}</h2>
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
                    <dd class="font-medium">{{ $bunch->ownerLabel() }}</dd>
                    <dt class="text-gray-500">Ce l'ha</dt>
                    <dd class="font-medium">{{ $bunch->holderLabel() }}@if($delegated && ! $bunch->holder_id) <span class="text-xs text-gray-500">(esterno)</span>@endif</dd>
                    @if($delegated)
                        <dt class="text-gray-500">Motivo</dt>
                        <dd>{{ $bunch->delegation_reason }}</dd>
                        <dt class="text-gray-500">Dal</dt>
                        <dd>{{ $bunch->delegated_at?->format('d/m/Y') }}</dd>
                        @if($bunch->expected_return_on)
                            <dt class="text-gray-500">Da restituire entro</dt>
                            <dd class="{{ $overdue ? 'text-rose-600 font-semibold' : '' }}">{{ $bunch->expected_return_on->format('d/m/Y') }}</dd>
                        @endif
                    @endif
                </dl>

                @if($bunch->notes)
                    <p class="text-xs text-gray-500 whitespace-pre-line">{{ $bunch->notes }}</p>
                @endif

                @if($canReturn)
                    <form method="POST" action="{{ route('key-bunches.return', $bunch) }}" onsubmit="return confirm('Segnare il mazzo come restituito a {{ $bunch->ownerLabel() }}?')">
                        @csrf
                        <button type="submit" class="btn-secondary">Segna come restituito</button>
                    </form>
                @endif

                @if($canDelegate)
                    <details class="rounded-xl border border-brand-200 p-3">
                        <summary class="cursor-pointer text-sm font-medium">{{ $delegated ? 'Affida a un\'altra persona' : 'Presta il mazzo' }}</summary>
                        <form method="POST" action="{{ route('key-bunches.delegate', $bunch) }}" class="space-y-3 mt-3">
                            @csrf
                            <div>
                                <label class="field-label" for="holder_id_{{ $bunch->id }}">Utente registrato</label>
                                <select id="holder_id_{{ $bunch->id }}" name="holder_id" class="field">
                                    <option value="">—</option>
                                    @foreach($people as $person)
                                        @continue($person->id === $bunch->owner_id)
                                        <option value="{{ $person->id }}">{{ $person->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="field-label" for="holder_name_{{ $bunch->id }}">oppure persona esterna (nome)</label>
                                <input type="text" id="holder_name_{{ $bunch->id }}" name="holder_name" maxlength="100" class="field">
                            </div>
                            <div>
                                <label class="field-label" for="reason_{{ $bunch->id }}">Motivo</label>
                                <input type="text" id="reason_{{ $bunch->id }}" name="reason" maxlength="255" required class="field" placeholder="Es. apre lui la sede giovedì">
                            </div>
                            <div>
                                <label class="field-label" for="return_{{ $bunch->id }}">Restituzione prevista (facoltativa)</label>
                                <input type="date" id="return_{{ $bunch->id }}" name="expected_return_on" min="{{ now()->toDateString() }}" class="field">
                            </div>
                            <button type="submit" class="btn-primary">Conferma prestito</button>
                        </form>
                    </details>
                @endif

                @if($bunch->logs->isNotEmpty())
                    <details class="text-xs">
                        <summary class="cursor-pointer text-gray-500">Storico ({{ $bunch->logs->count() }})</summary>
                        <ul class="mt-2 space-y-1">
                            @foreach($bunch->logs as $log)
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
                        <summary class="cursor-pointer text-sm font-medium">Modifica mazzo</summary>
                        <form method="POST" action="{{ route('key-bunches.update', $bunch) }}" class="space-y-3 mt-3">
                            @csrf
                            @method('PUT')
                            <div>
                                <label class="field-label" for="name_{{ $bunch->id }}">Nome</label>
                                <input type="text" id="name_{{ $bunch->id }}" name="name" value="{{ $bunch->name }}" required maxlength="100" class="field">
                            </div>
                            <div>
                                <label class="field-label" for="owner_{{ $bunch->id }}">Proprietario (CD)</label>
                                <select id="owner_{{ $bunch->id }}" name="owner_id" class="field" required>
                                    @foreach($owners as $owner)
                                        <option value="{{ $owner->id }}" @selected($owner->id === $bunch->owner_id)>{{ $owner->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="field-label" for="notes_{{ $bunch->id }}">Note</label>
                                <input type="text" id="notes_{{ $bunch->id }}" name="notes" value="{{ $bunch->notes }}" maxlength="500" class="field">
                            </div>
                            <button type="submit" class="btn-primary">Salva</button>
                        </form>
                        <form method="POST" action="{{ route('key-bunches.destroy', $bunch) }}" class="mt-3" onsubmit="return confirm('Eliminare «{{ $bunch->name }}» e il suo storico?')">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn-secondary text-rose-700">Elimina mazzo</button>
                        </form>
                    </details>
                @endif
            </div>
        @endforeach
    </div>

    @if($canManage)
        <div class="panel p-5 sm:p-6 max-w-xl">
            <h2 class="text-lg font-semibold text-brand-950 mb-3">Aggiungi mazzi</h2>
            <form method="POST" action="{{ route('key-bunches.store') }}" class="space-y-3">
                @csrf
                <div>
                    <label class="field-label" for="new_count">Quanti mazzi aggiungere</label>
                    <input type="number" id="new_count" name="count" value="{{ old('count', 1) }}" min="1" max="20" required class="field">
                    <p class="text-xs text-gray-500 mt-1">Si chiameranno «Mazzo {{ \App\Models\KeyBunch::nextNumber() }}», «Mazzo {{ \App\Models\KeyBunch::nextNumber() + 1 }}»… e così via.</p>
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
                <button type="submit" class="btn-primary">Aggiungi</button>
            </form>
        </div>
    @endif
</div>
@endsection
