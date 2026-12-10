<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Une relance d'un commerce (appel, WhatsApp) pour le faire payer son abonnement.
 */
class SubscriptionFollowup extends Model
{
    public const OUTCOMES = [
        'no_answer'      => 'Pas de réponse',
        'callback'       => 'À rappeler',
        'promised'       => 'Promet de payer',
        'needs_help'     => 'Besoin d\'aide (menu, paiement…)',
        'not_interested' => 'Pas intéressé',
    ];

    protected $fillable = [
        'restaurant_id',
        'user_id',
        'outcome',
        'note',
        'next_contact_on',
    ];

    protected function casts(): array
    {
        return [
            'next_contact_on' => 'date',
        ];
    }

    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function outcomeLabel(): string
    {
        return self::OUTCOMES[$this->outcome] ?? $this->outcome;
    }
}
