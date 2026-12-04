<?php

namespace App\Telegram\Flows;

use App\Models\User;
use Carbon\Carbon;

/**
 * /evento (solo CD e Admin): crea un evento associativo (cena, torneo...). Stessi passi di /nuova ma senza gruppo
 * e senza orario predefinito. Non conta sulla capienza delle stanze e non blocca altri eventi; l'unico divieto
 * è sovrapporsi a un'assemblea (lo controlla App\Actions\CreateEvent).
 */
class NewAssociationEventFlow extends NewSessionFlow
{
    public static function code(): string
    {
        return 'v';
    }

    protected function type(): string
    {
        return 'association_event';
    }

    protected function usesGroups(): bool
    {
        return false;
    }

    protected function heading(): string
    {
        return 'Nuovo evento associativo';
    }

    protected function subject(): string
    {
        return 'l\'evento';
    }

    protected function createdText(): string
    {
        return 'Evento creato';
    }

    protected function dayMode(): string
    {
        return 'any';
    }

    protected function dayPrompt(): string
    {
        return 'Per quale giorno?';
    }

    protected function unavailableText(): string
    {
        return 'Il giorno scelto non è disponibile.';
    }

    protected function dayAcceptable(Carbon $day): bool
    {
        return true;
    }

    protected function hasDefaultTime(): bool
    {
        return false;
    }

    protected function denial(User $user): ?string
    {
        return $user->isStaff() ? null : 'Solo il CD o l\'Admin possono creare eventi associativi.';
    }
}
