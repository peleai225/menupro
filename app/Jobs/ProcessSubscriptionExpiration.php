<?php

namespace App\Jobs;

use App\Enums\SubscriptionStatus;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Notifications\SubscriptionExpiredNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessSubscriptionExpiration implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        Log::info('Processing subscription expirations...');

        // Get all active subscriptions that have expired (withoutGlobalScopes car ce job tourne hors contexte HTTP)
        $expiredSubscriptions = Subscription::withoutGlobalScopes()
            ->where('status', SubscriptionStatus::ACTIVE)
            ->where('ends_at', '<', now())
            ->with('restaurant.owner')
            ->get();

        foreach ($expiredSubscriptions as $subscription) {
            $this->processExpiredSubscription($subscription);
        }

        Log::info("Processed {$expiredSubscriptions->count()} expired subscriptions.");

        // Fin de la période de grâce : commandes en ligne suspendues
        $blocked = app(\App\Services\OrderGracePeriod::class)->blockExpired();
        Log::info("Grace period over for {$blocked} restaurant(s).");
    }

    /**
     * Process a single expired subscription
     */
    protected function processExpiredSubscription(Subscription $subscription): void
    {
        try {
            // Mark subscription as expired
            $subscription->update([
                'status' => SubscriptionStatus::EXPIRED,
            ]);

            $restaurant = $subscription->restaurant;

            // Restaurant supprimé (soft delete) : abonnement clos sans blocage ni notification
            // (avant : « Attempt to read property "id" on null » à chaque passage du job).
            if (!$restaurant) {
                $subscription->update(['expired_notification_sent_at' => $subscription->expired_notification_sent_at ?? now()]);
                Log::info('Subscription expired for a deleted restaurant (no notification)', [
                    'subscription_id' => $subscription->id,
                    'restaurant_id' => $subscription->restaurant_id,
                ]);

                return;
            }

            // Ancien abonnement en doublon alors qu'un plus récent est encore valide (renouvellement) :
            // on le clôt sans bloquer le restaurant ni le prévenir.
            if (Subscription::hasOtherValidFor($restaurant->id, $subscription->id)) {
                $subscription->update(['expired_notification_sent_at' => $subscription->expired_notification_sent_at ?? now()]);
                return;
            }

            // Pas de blocage à l'échéance : période de grâce (plans.order_grace_days), puis
            // OrderGracePeriod::blockExpired() suspend les commandes et passe en EXPIRED.

            // Send notification if not already sent
            if (!$subscription->expired_notification_sent_at && $restaurant->owner) {
                $restaurant->owner->notify(new SubscriptionExpiredNotification($subscription));
                $subscription->update(['expired_notification_sent_at' => now()]);
            }

            Log::info("Subscription expired for restaurant: {$restaurant->name}", [
                'restaurant_id' => $restaurant->id,
                'subscription_id' => $subscription->id,
            ]);

        } catch (\Exception $e) {
            Log::error("Failed to process subscription expiration", [
                'subscription_id' => $subscription->id,
                'restaurant_id'   => $subscription->restaurant_id ?? null,
                'error'           => $e->getMessage(),
                'trace'           => $e->getTraceAsString(),
            ]);
            // Exception intentionnellement avalée : les abonnements sont traités indépendamment en boucle
        }
    }
}

