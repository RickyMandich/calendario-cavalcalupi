<?php

namespace App\Telegram\Flows;

use App\Models\User;
use App\Services\CalendarScheduler;
use Carbon\Carbon;

/**
 * /assemblea (solo CD e Admin): crea un'assemblea. Stessi passi di /nuova ma senza gruppo e senza orario predefinito.
 * Un'assemblea esclude ogni altro evento nello stesso orario e richiede un giorno con almeno una stanza:
 * le regole le applica App\Actions\CreateEvent.
 */
class NewAssemblyFlow extends NewSessionFlow
{
    public static function code(): string
    {
        return 'e';
    }

    protected function type(): string
    {
        return 'assembly';
    }

    protected function usesGroups(): bool
    {
        return false;
    }

    protected function heading(): string
    {
        return 'Nuova assemblea';
    }

    protected function subject(): string
    {
        return 'l\'assemblea';
    }

    protected function createdText(): string
    {
        return 'Assemblea creata';
    }

    protected function dayMode(): string
    {
        return 'rooms';
    }

    protected function dayPrompt(): string
    {
        return 'Per quale giorno? Ti mostro i giorni con almeno una stanza.';
    }

    protected function unavailableText(): string
    {
        return 'Il giorno scelto non ha stanze disponibili.';
    }

    protected function dayAcceptable(Carbon $day): bool
    {
        return app(CalendarScheduler::class)->capacityOn($day) > 0;
    }

    protected function hasDefaultTime(): bool
    {
        return false;
    }

    protected function denial(User $user): ?string
    {
        return $user->isStaff() ? null : 'Solo il CD o l\'Admin possono creare assemblee.';
    }
}
