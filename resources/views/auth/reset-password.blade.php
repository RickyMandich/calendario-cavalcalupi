@extends('layouts.app', ['title' => $invite ? 'Attiva il tuo account' : 'Nuova password'])

@section('content')
<div class="max-w-md mx-auto my-8">
    <div class="panel p-8 rounded-2xl shadow-xl">
        <div class="text-center mb-6">
            <img src="{{ \App\Support\Icons::url('android-chrome-192x192.png') }}" alt="" width="56" height="56" class="w-14 h-14 rounded-2xl mx-auto mb-3 shadow-md shadow-brand-600/20">
            <h1 class="text-2xl font-bold text-brand-950 tracking-tight">{{ $invite ? 'Attiva il tuo account' : 'Scegli una nuova password' }}</h1>
            <p class="text-xs text-gray-500 mt-1">{{ $email }}</p>
        </div>

        <form method="POST" action="{{ $action }}" class="space-y-4">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <input type="hidden" name="email" value="{{ $email }}" autocomplete="username">

            <div>
                <label for="password" class="field-label">Password (almeno 8 caratteri)</label>
                <input type="password" id="password" name="password" required minlength="8" autocomplete="new-password" autofocus class="field">
            </div>

            <div>
                <label for="password_confirmation" class="field-label">Ripeti la password</label>
                <input type="password" id="password_confirmation" name="password_confirmation" required minlength="8" autocomplete="new-password" class="field">
            </div>

            <button type="submit" class="btn-primary w-full py-2.5 text-sm">Salva la password</button>
        </form>
    </div>
</div>
@endsection
