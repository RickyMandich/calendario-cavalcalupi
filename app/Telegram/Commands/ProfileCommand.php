<?php

namespace App\Telegram\Commands;

use App\Services\Telegram\MessageFormatter;
use App\Telegram\Context;

/**
 * /profilo: pulsanti «Apri nel browser» per ciò che il bot non fa (profilo e, secondo il ruolo, le sezioni
 * di amministrazione). Il bot non mostra né modifica dati: l'accesso lo controlla il sito.
 */
class ProfileCommand
{
    public function handle(Context $ctx, string $args = ''): void
    {
        $user = $ctx->user;

        $links = [
            'Il mio profilo' => route('profile.edit'),
            'Segnalazioni' => route('reports.index'),
            'Chiavi dell\'associazione' => route('keys.index'),
        ];

        if ($user->isStaff()) {
            $links += [
                'Gruppi e membri' => route('admin.groups.index'),
                'Stanze e capienza' => route('admin.rooms.index'),
                'Utenti e ruoli' => route('admin.users.index'),
                'Importa da Excel' => route('admin.import.create'),
            ];
        }

        if ($user->hasRole('ADMIN')) {
            $links['Log'] = url('/log-viewer');
        }

        $text = 'Collegato come <b>'.MessageFormatter::e($user->name).'</b>.'
            ."\nQueste cose si fanno dal sito:";

        $buttons = [];
        foreach ($links as $label => $url) {
            $button = MessageFormatter::button($label, $url);
            if ($button) {
                $buttons[] = $button;
            } else {
                // URL non accettato da Telegram (es. localhost in sviluppo): lo si scrive nel testo.
                $text .= "\n".MessageFormatter::e($label).': '.MessageFormatter::e($url);
            }
        }

        $keyboard = MessageFormatter::keyboard($buttons);

        $ctx->reply($text, $keyboard ? ['reply_markup' => $keyboard] : []);
    }
}
