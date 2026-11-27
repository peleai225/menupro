<?php

namespace App\Services;

use App\Enums\RestaurantStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Restaurant;
use App\Models\Subscription;
use Illuminate\Support\Facades\Log;

/**
 * Période de grâce des commandes après la fin d'un essai ou d'un abonnement.
 *
 * Les jobs d'expiration (ProcessTrialExpiration, ProcessSubscriptionExpiration) clôturent
 * l'abonnement et préviennent le commerçant à l'échéance, SANS bloquer : pendant
 * config('plans.order_grace_days') jours, les clients commandent toujours et le commerçant
 * voit « abonnement à renouveler ». Ensuite, blockExpired() suspend les commandes en ligne
 * (et passe en EXPIRED un commerce dont le dernier abonnement était payant, comme avant).
 */
class OrderGracePeriod
{
    /** @return int nombre de commerces bloqués */
    public function blockExpired(): int
    {
        $cutoff = now()->subDays((int) config('plans.order_grace_days', 3));
        $blocked = 0;

        Restaurant::query()
            ->where('status', RestaurantStatus::ACTIVE)
            ->where('orders_blocked', false)
            ->whereNotNull('subscription_ends_at')
            ->where('subscription_ends_at', '<=', $cutoff)
            // Seulement les commerces dont un essai / abonnement a réellement expiré
            ->whereHas('subscriptions', fn ($q) => $q->withoutGlobalScope('restaurant')
                ->where('status', SubscriptionStatus::EXPIRED))
            ->whereDoesntHave('subscriptions', fn ($q) => $q->withoutGlobalScope('restaurant')
                ->whereIn('status', [SubscriptionStatus::ACTIVE, SubscriptionStatus::TRIAL])
                ->where('ends_at', '>', now()))
            ->get()
            ->each(function (Restaurant $restaurant) use (&$blocked) {
                $last = Subscription::withoutGlobalScopes()
                    ->where('restaurant_id', $restaurant->id)
                    ->where('status', SubscriptionStatus::EXPIRED)
                    ->orderByDesc('ends_at')
                    ->first();
                $wasPaid = $last && !$last->is_trial;

                $restaurant->update(['orders_blocked' => true]
                    + ($wasPaid ? ['status' => RestaurantStatus::EXPIRED] : []));
                $blocked++;

                Log::info('Commandes en ligne suspendues après la période de grâce', [
                    'restaurant_id' => $restaurant->id,
                    'ended_at' => $restaurant->subscription_ends_at?->toIso8601String(),
                    'was_paid' => $wasPaid,
                ]);
            });

        return $blocked;
    }
}
