<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Segnalazione o richiesta di un utente al CD (bug, funzione scomoda, nuova funzione, domanda).
 */
class Report extends Model
{
    /** Tipo => etichetta. */
    public const TYPES = [
        'bug' => 'Problema',
        'improvement' => 'Funzione scomoda',
        'feature' => 'Nuova funzione',
        'question' => 'Domanda',
    ];

    /** Tipi tecnici (riguardano il software): li gestiscono solo gli Admin. Le domande le gestisce anche il CD. */
    public const TECHNICAL_TYPES = ['bug', 'improvement', 'feature'];

    /** Spiegazione di una riga per ogni tipo, mostrata nel modulo. */
    public const TYPE_HINTS = [
        'bug' => 'Qualcosa non funziona come dovrebbe.',
        'improvement' => 'Una cosa che c\'è ma è scomoda da usare.',
        'feature' => 'Una cosa che oggi il sito non fa e vorresti avere.',
        'question' => 'Non capisci come funziona qualcosa.',
    ];

    /** Stato => etichetta. */
    public const STATUSES = [
        'open' => 'Aperta',
        'in_progress' => 'In lavorazione',
        'resolved' => 'Risolta',
        'rejected' => 'Non accolta',
    ];

    private const STATUS_BADGES = [
        'open' => 'bg-amber-100 text-amber-800 border-amber-300',
        'in_progress' => 'bg-sky-100 text-sky-800 border-sky-300',
        'resolved' => 'bg-brand-100 text-brand-800 border-brand-300',
        'rejected' => 'bg-gray-100 text-gray-700 border-gray-300',
    ];

    protected $fillable = [
        'user_id', 'type', 'title', 'description', 'page_url', 'status', 'closed_at', 'closed_by',
    ];

    protected function casts(): array
    {
        return [
            'closed_at' => 'datetime',
        ];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(ReportComment::class)->orderBy('created_at')->orderBy('id');
    }

    public function isTechnical(): bool
    {
        return in_array($this->type, self::TECHNICAL_TYPES, true);
    }

    /** Admin: tutte; CD: solo quelle non tecniche (domande); Membro: nessuna (vede solo le proprie). */
    public function canBeHandledBy(User $user): bool
    {
        return $user->hasRole('ADMIN') || ($user->hasRole('CD') && ! $this->isTechnical());
    }

    /** Segnalazioni che $user può gestire (vedi canBeHandledBy). */
    public function scopeHandledBy(Builder $query, User $user): Builder
    {
        if ($user->hasRole('ADMIN')) {
            return $query;
        }

        return $user->hasRole('CD')
            ? $query->whereNotIn('type', self::TECHNICAL_TYPES)
            : $query->whereRaw('1 = 0');
    }

    /** Aperta o in lavorazione. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', ['open', 'in_progress']);
    }

    public function isClosed(): bool
    {
        return in_array($this->status, ['resolved', 'rejected'], true);
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function statusBadgeClasses(): string
    {
        return self::STATUS_BADGES[$this->status] ?? self::STATUS_BADGES['open'];
    }

    /** Utenti con email verificata che gestiscono questa segnalazione (Admin, più CD se non è tecnica). */
    public function handlers()
    {
        return User::role($this->isTechnical() ? ['ADMIN'] : ['ADMIN', 'CD'])
            ->whereNotNull('email_verified_at')
            ->get();
    }

    /** Cosa chiedere, per tipo, nel testo da incollare a Claude. */
    private const BRIEF_TASKS = [
        'bug' => 'Trova la causa e correggi il problema; aggiungi un test di regressione.',
        'improvement' => 'Rendi questa funzione più comoda come descritto, senza rompere il comportamento attuale.',
        'feature' => 'Implementa la funzione richiesta.',
    ];

    /**
     * Testo compatto (markdown, senza fronzoli) con tutto ciò che serve per far intervenire Claude sul codice:
     * dati della segnalazione, pagina interessata, conversazione e compito. Solo per le segnalazioni tecniche.
     */
    public function toDevBrief(): string
    {
        $this->loadMissing(['author', 'comments.author']);

        $lines = [
            "# Segnalazione #{$this->id} [{$this->type}] {$this->title}",
            "Stato: {$this->status} | Autore: ".($this->author?->name ?? 'utente eliminato').' | '.$this->created_at->format('Y-m-d'),
        ];

        if ($this->page_url) {
            $lines[] = "Pagina: {$this->page_url}";
        }

        $lines[] = '';
        $lines[] = trim($this->description);

        if ($this->comments->isNotEmpty()) {
            $lines[] = '';
            $lines[] = '## Messaggi';
            foreach ($this->comments as $comment) {
                $who = ($comment->author?->name ?? 'utente eliminato').($comment->author?->isStaff() ? ' (CD/Admin)' : '');
                $lines[] = "- {$who}, {$comment->created_at->format('Y-m-d')}: ".trim(preg_replace('/\s*\R\s*/', ' / ', $comment->body));
            }
        }

        $lines[] = '';
        $lines[] = '## Compito';
        $lines[] = self::BRIEF_TASKS[$this->type] ?? 'Valuta e intervieni sul codice.';
        $lines[] = 'Segui il flusso del progetto (README, .agent/rules, todo.md).';

        return implode("\n", $lines);
    }

    /** Imposta lo stato tenendo coerenti `closed_at` e `closed_by`. */
    public function changeStatus(string $status, ?User $by): void
    {
        $closed = in_array($status, ['resolved', 'rejected'], true);

        $this->forceFill([
            'status' => $status,
            'closed_at' => $closed ? now() : null,
            'closed_by' => $closed ? $by?->id : null,
        ])->save();
    }
}
