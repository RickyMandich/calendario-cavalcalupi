<?php

namespace App\Telegram\Flows;

use App\Actions\UpdateEvent;
use App\Exceptions\SchedulingException;
use App\Models\TelegramConversation;
use App\Services\Telegram\MessageFormatter;
use App\Telegram\Context;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

/**
 * /modifica: cambia titolo o descrizione di una sessione. Passi: sessione → campo → nuovo testo → conferma.
 * Giorno e orario non si cambiano da qui: per il giorno c'è /sposta, per le correzioni eccezionali dello staff il sito.
 * Il CD e l'Admin vedono anche assemblee ed eventi associativi.
 */
class EditSessionFlow extends Flow
{
    private const FIELDS = [
        'title' => ['column' => 'title', 'name' => 'titolo', 'max' => 255],
        'desc' => ['column' => 'description', 'name' => 'descrizione', 'max' => 2000],
    ];

    public static function code(): string
    {
        return 'm';
    }

    public function handle(Context $ctx, string $args = ''): void
    {
        $this->begin($ctx, 'pick');

        $this->showSessionPicker($ctx, $this->header($ctx), 0, true);
    }

    protected function onCallback(Context $ctx, string $action, ?string $arg): void
    {
        $conversation = $this->requireConversation($ctx);
        if (! $conversation) {
            return;
        }

        match ($action) {
            'sp' => $this->expect($ctx, $conversation, 'pick') ? $this->showSessionPicker($ctx, $this->header($ctx), (int) $arg, true) : null,
            'e' => $this->pickEvent($ctx, $conversation, (int) $arg),
            'f' => $this->pickField($ctx, $conversation, (string) $arg),
            'ok' => $this->save($ctx, $conversation),
            default => $ctx->answer(),
        };
    }

    public function text(Context $ctx, TelegramConversation $conversation): void
    {
        if ($conversation->step !== 'text') {
            parent::text($ctx, $conversation);

            return;
        }

        $field = self::FIELDS[$conversation->value('field')] ?? null;
        $event = $this->findManageableEvent($ctx, (int) $conversation->value('event_id'));
        if (! $field || ! $event) {
            $this->done($ctx, 'Non è più possibile modificare questo evento.');

            return;
        }

        $value = trim($ctx->text);

        // Per la descrizione «-» significa «toglila».
        $new = $field['column'] === 'description' && $value === '-' ? null : $value;

        if ($new === '' || ($new !== null && mb_strlen($new) > $field['max'])) {
            $ctx->reply("Il {$field['name']} deve avere da 1 a {$field['max']} caratteri. Riprova.");

            return;
        }

        $conversation->advance('confirm', ['value' => $new]);

        $old = $event->{$field['column']};

        $text = '<b>Modifica '.$field['name'].'</b>'
            ."\n".($event->type === 'session' ? 'Sessione' : 'Evento').': '.MessageFormatter::e(MessageFormatter::label($event))
            ."\nPrima: ".MessageFormatter::e($old !== null && $old !== '' ? Str::limit($old, 200) : '(vuoto)')
            ."\nDopo: ".MessageFormatter::e($new !== null ? Str::limit($new, 200) : '(vuoto)')
            ."\n\nConfermi?";

        $this->show($ctx, $text, [[$this->button('✅ Conferma', 'ok')], [$this->cancelButton()]]);
    }

    private function header(Context $ctx): string
    {
        return $ctx->user->isStaff()
            ? 'Quale sessione, assemblea o evento vuoi modificare?'
            : 'Quale sessione vuoi modificare?';
    }

    private function pickEvent(Context $ctx, TelegramConversation $conversation, int $eventId): void
    {
        if (! $this->expect($ctx, $conversation, 'pick')) {
            return;
        }

        $event = $this->findManageableEvent($ctx, $eventId);
        if (! $event) {
            $this->alert($ctx, 'Non puoi modificare questo evento.');

            return;
        }

        $conversation->advance('field', ['event_id' => $event->id]);

        $this->show($ctx, 'Cosa vuoi cambiare di <i>'.MessageFormatter::e(MessageFormatter::label($event)).'</i>?', [
            [$this->button('Titolo', 'f', 'title')],
            [$this->button('Descrizione', 'f', 'desc')],
            [$this->cancelButton()],
        ]);
    }

    private function pickField(Context $ctx, TelegramConversation $conversation, string $key): void
    {
        if (! $this->expect($ctx, $conversation, 'field')) {
            return;
        }

        $field = self::FIELDS[$key] ?? null;
        if (! $field) {
            $ctx->answer();

            return;
        }

        $conversation->advance('text', ['field' => $key]);

        $prompt = $key === 'desc'
            ? 'Scrivi la nuova descrizione qui sotto (oppure «-» per toglierla).'
            : 'Scrivi il nuovo titolo qui sotto.';

        $this->show($ctx, $prompt, [[$this->cancelButton()]]);
    }

    private function save(Context $ctx, TelegramConversation $conversation): void
    {
        if (! $this->expect($ctx, $conversation, 'confirm')) {
            return;
        }

        $field = self::FIELDS[$conversation->value('field')] ?? null;
        $event = $this->findManageableEvent($ctx, (int) $conversation->value('event_id'));
        if (! $field || ! $event) {
            $this->done($ctx, 'Non è più possibile modificare questo evento.');

            return;
        }

        try {
            $event = app(UpdateEvent::class)->handle($event, [$field['column'] => $conversation->value('value')], $ctx->user);
        } catch (SchedulingException|AuthorizationException $e) {
            $this->failure($ctx, $e);

            return;
        }

        $this->done($ctx, ($event->type === 'session' ? '✅ Sessione aggiornata: ' : '✅ Evento aggiornato: ')
            .'<i>'.MessageFormatter::e(MessageFormatter::label($event)).'</i>.');
    }
}
