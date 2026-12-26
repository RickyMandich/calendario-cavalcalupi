@extends('layouts.app', ['title' => 'Modifica utente'])

@section('content')
<div class="max-w-md mx-auto">
    <div class="panel p-6 rounded-2xl">
        <h2 class="text-xl font-semibold mb-2">Modifica utente</h2>
        <p class="text-xs text-gray-500 mb-4">Se cambi l'email, l'indirizzo va confermato di nuovo: parte subito la mail. Ruolo e gruppi restano.</p>

        <form method="POST" action="{{ route('admin.users.update', $user) }}" class="space-y-4">
            @csrf
            @method('PUT')
            <div>
                <label for="name" class="field-label">Nome</label>
                <input type="text" id="name" name="name" value="{{ old('name', $user->name) }}" required maxlength="255" class="field">
            </div>
            <div>
                <label for="email" class="field-label">Email</label>
                <input type="email" id="email" name="email" value="{{ old('email', $user->email) }}" required maxlength="255" class="field">
            </div>
            <div class="flex justify-end gap-2">
                <a href="{{ route('admin.users.index') }}" class="btn-secondary">Indietro</a>
                <button type="submit" class="btn-primary">Salva</button>
            </div>
        </form>
    </div>
</div>
@endsection
