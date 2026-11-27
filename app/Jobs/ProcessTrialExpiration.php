<?php

namespace App\Jobs;

use App\Enums\RestaurantStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Notifications\TrialExpiringNotification;
use App\Notifications\TrialExpiredNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessTrialExpiration implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        Log::info('[Trial] Processing trial subscriptions...');

        // Find expiring trials (3 days before expiration) — withoutGlobalScopes car ce job tourne hors contexte HTTP
        $expiringTrials = Subscription::withoutGlobalScopes()
            ->where('status', SubscriptionStatus::TRIAL)
            ->where('ends_at', '<=', now()->addDays(3))
            ->where('ends_at', '>', now()->addDays(2))
            ->whereNull('reminder_sent_at')
            ->with('restaurant.users')
            ->get();

        foreach ($expiringTrials as $subscription) {
            $this->sendExpiringNotification($subscription);
        }

        // Find trials expiring tomorrow (1 day before)
        // On retire le whereNull car J-3 a déjà renseigné reminder_sent_at.
        // On accepte un 2ème rappel si reminder_sent_at date de plus d'1 jour (le rappel J-3).
        $trialsExpiringTomorrow = Subscription::withoutGlobalScopes()
            ->where('status', SubscriptionStatus::TRIAL)
            ->where('ends_at', '<=', now()->addDay())
            ->where('ends_at', '>', now())
            ->where(function ($q) {
                $q->whereNull('reminder_sent_at')
                  ->orWhere('reminder_sent_at', '<', now()->subDay());
            })
            ->with('restaurant.users')
            ->get();

        foreach ($trialsExpiringTomorrow as $subscription) {
            $this->sendExpiringNotification($subscription, 1);
        }

        // Find expired trials
        $expiredTrials = Subscription::withoutGlobalScopes()
            ->where('status', SubscriptionStatus::TRIAL)
            ->where('ends_at', '<=', now())
            ->whereNull('expired_notification_sent_at')
            ->with('restaurant')
            ->get();

        foreach ($expiredTrials as $subscription) {
            $this->expireTrial($subscription);
        }

        // Fin de la période de grâce : commandes en ligne suspendues
        $blocked = app(\App\Services\OrderGracePeriod::class)->blockExpired();

        Log::info('[Trial] Processed trials', [
            'expiring' => $expiringTrials->count(),
            'expiring_tomorrow' => $trialsExpiringTomorrow->count(),
            'expired' => $expiredTrials->count(),
            'blocked_after_grace' => $blocked,
        ]);
    }

    /**
     * Send expiring notification
     */
    protected function sendExpiringNotification(Subscription $subscription, int $daysLeft = 3): void
    {
        $restaurant = $subscription->restaurant;

        // Restaurant supprimé : pas de rappel (et plus de plantage du job entier)
        if (!$restaurant) {
            $subscription->markReminderSent();
            return;
        }

        $restaurant->users()
            ->whereIn('role', [\App\Enums\UserRole::RESTAURANT_ADMIN])
            ->each(function ($user) use ($subscription, $daysLeft) {
                $user->notify(new TrialExpiringNotification($subscription, $daysLeft));
            });

        // + rappel WhatsApp (J-3 et J-1) — jamais bloquant
        app(\App\Services\SubscriptionReminderWhatsApp::class)->sendExpiring($subscription, $daysLeft);

        $subscription->markReminderSent();
    }

    /**
     * Expire trial subscription
     */
    protected function expireTrial(Subscription $subscription): void
    {
        $restaurant = $subscription->restaurant;

        // Mark subscription as expired
        $subscription->update([
            'status' => SubscriptionStatus::EXPIRED,
        ]);

        // Restaurant supprimé (soft delete) : essai clos sans blocage ni notification
        // (avant : « Attempt to read property "id" on null », le job plantait chaque nuit)
        if (!$restaurant) {
            $subscription->markExpiredNotificationSent();
            return;
        }

        // Le restaurant a déjà souscrit un abonnement valide : on clôt l'essai sans bloquer ni prévenir
        if (Subscription::hasOtherValidFor($restaurant->id, $subscription->id)) {
            $subscription->markExpiredNotificationSent();
            return;
        }

        // Pas de blocage à l'échéance : période de grâce (plans.order_grace_days), puis
        // OrderGracePeriod::blockExpired() suspend les commandes en ligne.

        // Send expiration notification
        $restaurant->users()
            ->whereIn('role', [\App\Enums\UserRole::RESTAURANT_ADMIN])
            ->each(function ($user) use ($subscription) {
                $user->notify(new TrialExpiredNotification($subscription));
            });

        $subscription->markExpiredNotificationSent();

        Log::info('[Trial] Trial expired', [
            'restaurant_id' => $restaurant->id,
            'subscription_id' => $subscription->id,
        ]);
    }
}
