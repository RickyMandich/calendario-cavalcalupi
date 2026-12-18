@extends('layouts.app', ['title' => 'Nuova segnalazione'])

@section('content')
<div class="max-w-2xl mx-auto space-y-6">
    <div>
        <h1 class="text-3xl font-extrabold text-brand-950 tracking-tight">Nuova segnalazione</h1>
        <p class="text-xs text-gray-500 mt-1">Il CD riceve un avviso e ti risponde nella pagina della segnalazione.</p>
    </div>

    <form method="POST" action="{{ route('reports.store') }}" class="panel p-5 sm:p-6 space-y-5">
        @csrf

        <fieldset>
            <legend class="field-label">Di cosa si tratta?</legend>
            <div class="grid gap-2 sm:grid-cols-2 mt-1">
                @foreach(\App\Models\Report::TYPES as $value => $label)
                    <label class="flex items-start gap-2 p-3 rounded-xl border border-brand-200 cursor-pointer has-[:checked]:bg-brand-50 has-[:checked]:border-brand-500">
                        <input type="radio" name="type" value="{{ $value }}" class="mt-1" @checked(old('type', $selectedType) === $value) required>
                        <span>
                            <span class="block text-sm font-medium">{{ $label }}</span>
                            <span class="block text-xs text-gray-500">{{ \App\Models\Report::TYPE_HINTS[$value] }}</span>
                        </span>
                    </label>
                @endforeach
            </div>
            <p class="text-xs text-gray-500 mt-2">Problemi, funzioni scomode e nuove funzioni sul sito le legge l'Admin; le domande le legge il CD.</p>
        </fieldset>

        <div>
            <label for="title" class="field-label">Titolo</label>
            <input type="text" id="title" name="title" value="{{ old('title') }}" required maxlength="150" class="field" placeholder="In breve, di cosa si tratta">
        </div>

        <div>
            <label for="description" class="field-label">Descrizione</label>
            <textarea id="description" name="description" rows="7" required maxlength="5000" class="field"
                placeholder="Cosa è successo o cosa vorresti? Se è un problema: cosa stavi facendo e cosa ti aspettavi.">{{ old('description') }}</textarea>
        </div>

        <div>
            <label for="page_url" class="field-label">Pagina interessata (facoltativo)</label>
            <input type="text" id="page_url" name="page_url" value="{{ old('page_url', $page) }}" maxlength="500" class="field">
        </div>

        <div class="flex flex-wrap gap-2">
            <button type="submit" class="btn-primary">Invia segnalazione</button>
            <a href="{{ route('reports.index') }}" class="btn-secondary">Annulla</a>
        </div>
    </form>
</div>
@endsection
