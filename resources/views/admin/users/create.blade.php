@extends('layouts.app', ['title' => 'Nuovo utente'])

@section('content')
<div class="max-w-md mx-auto">
    <div class="panel p-6 rounded-2xl">
        <h2 class="text-xl font-semibold mb-2">Nuovo utente</h2>
        <p class="text-xs text-gray-500 mb-4">La persona riceve un invito via email (valido 7 giorni) per scegliere la password. Parte come Membro: ruolo e gruppi si assegnano dopo che ha accettato.</p>

        <form method="POST" action="{{ route('admin.users.store') }}" class="space-y-4">
            @csrf
            <div>
                <label for="name" class="field-label">Nome</label>
                <input type="text" id="name" name="name" value="{{ old('name') }}" required maxlength="255" autofocus class="field">
            </div>
            <div>
                <label for="email" class="field-label">Email</label>
                <input type="email" id="email" name="email" value="{{ old('email') }}" required maxlength="255" class="field">
            </div>
            <div class="flex justify-end gap-2">
                <a href="{{ route('admin.users.index') }}" class="btn-secondary">Indietro</a>
                <button type="submit" class="btn-primary">Crea e invita</button>
            </div>
        </form>
    </div>
</div>
@endsection
