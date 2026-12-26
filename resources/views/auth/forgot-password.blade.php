@extends('layouts.app', ['title' => 'Password dimenticata'])

@section('content')
<div class="max-w-md mx-auto my-8">
    <div class="panel p-8 rounded-2xl shadow-xl">
        <div class="text-center mb-6">
            <img src="{{ \App\Support\Icons::url('android-chrome-192x192.png') }}" alt="" width="56" height="56" class="w-14 h-14 rounded-2xl mx-auto mb-3 shadow-md shadow-brand-600/20">
            <h1 class="text-2xl font-bold text-brand-950 tracking-tight">Password dimenticata</h1>
            <p class="text-xs text-gray-500 mt-1">Scrivi la tua email: ti mandiamo il link per sceglierne una nuova</p>
        </div>

        <form method="POST" action="{{ route('password.email') }}" class="space-y-4">
            @csrf
            <div>
                <label for="email" class="field-label">Email</label>
                <input type="email" id="email" name="email" value="{{ old('email') }}" required autofocus class="field">
            </div>

            <button type="submit" class="btn-primary w-full py-2.5 text-sm">Invia il link</button>
        </form>

        <p class="text-center text-xs mt-4">
            <a href="{{ route('login') }}" class="text-brand-700 hover:underline">Torna all'accesso</a>
        </p>
    </div>
</div>
@endsection
