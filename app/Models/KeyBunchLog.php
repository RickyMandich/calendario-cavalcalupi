<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KeyBunchLog extends Model
{
    /** Azione => etichetta. */
    public const ACTIONS = [
        'created' => 'Mazzo creato',
        'updated' => 'Dati modificati',
        'owner_changed' => 'Cambio proprietario',
        'delegated' => 'Prestata',
        'returned' => 'Restituita',
    ];

    protected $fillable = ['key_bunch_id', 'actor_id', 'action', 'from_label', 'to_label', 'note'];

    public function bunch(): BelongsTo
    {
        return $this->belongsTo(KeyBunch::class, 'key_bunch_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function actionLabel(): string
    {
        return self::ACTIONS[$this->action] ?? $this->action;
    }
}
