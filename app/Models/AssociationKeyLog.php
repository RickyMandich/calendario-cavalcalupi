<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssociationKeyLog extends Model
{
    /** Azione => etichetta. */
    public const ACTIONS = [
        'created' => 'Chiave creata',
        'updated' => 'Dati modificati',
        'owner_changed' => 'Cambio proprietario',
        'delegated' => 'Prestata',
        'returned' => 'Restituita',
    ];

    protected $fillable = ['association_key_id', 'actor_id', 'action', 'from_label', 'to_label', 'note'];

    public function key(): BelongsTo
    {
        return $this->belongsTo(AssociationKey::class, 'association_key_id');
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
