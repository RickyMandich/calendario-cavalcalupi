@extends('layouts.app', ['title' => 'Collega Telegram'])

@section('content')
<div class="max-w-lg mx-auto space-y-6">
    <div>
        <h1 class="text-3xl font-extrabold text-brand-950 tracking-tight">Collega Telegram</h1>
        <p class="text-xs text-gray-500 mt-1">Collega il tuo account del sito al bot del calendario Cavalcalupi.</p>
    </div>

    <div class="panel p-5 sm:p-6 space-y-4">
        @if($errors->has('telegram'))
            <p class="text-sm text-rose-600">{{ $errors->first('telegram') }}</p>
        @endif

        @if($state === 'invalid')
            <p class="text-sm text-gray-900">Questo link non è valido o è scaduto.</p>
            <p class="text-xs text-gray-500">Scrivi <strong>/collega</strong> al bot su Telegram per riceverne uno nuovo (vale {{ \App\Models\TelegramLinkToken::TTL_MINUTES }} minuti e una sola volta).</p>

        @elseif($state === 'guest')
            <p class="text-sm text-gray-900">
                Stai collegando l'account Telegram <strong>{{ $telegramName }}</strong>.
            </p>
            <p class="text-xs text-gray-500">Accedi al sito, oppure registrati se non hai ancora un account: poi tornerai automaticamente qui per confermare.</p>
            <div class="flex flex-wrap gap-3">
                <a href="{{ route('login') }}" class="btn-primary">Accedi</a>
                <a href="{{ route('register') }}" class="btn-secondary">Registrati</a>
            </div>

        @else
            <p class="text-sm text-gray-900">
                Collegare l'account Telegram <strong>{{ $telegramName }}</strong> all'account del sito di <strong>{{ $user->name }}</strong>?
            </p>
            <p class="text-xs text-gray-500">
                Da Telegram potrai fare le stesse operazioni che il tuo ruolo permette sul sito. Il collegamento resta finché non lo togli (dal bot con /scollega o dal Profilo).
            </p>
            <form method="POST" action="{{ route('telegram.link.confirm', ['token' => $token]) }}" class="flex flex-wrap gap-3">
                @csrf
                <button type="submit" class="btn-primary">Sì, collega</button>
                <a href="{{ route('profile.edit') }}" class="btn-secondary">Annulla</a>
            </form>
        @endif
    </div>
</div>
@endsection
