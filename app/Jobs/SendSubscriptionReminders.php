<?php

namespace App\Jobs;

use App\Enums\SubscriptionStatus;
use App\Models\Subscription;
use App\Notifications\SubscriptionExpiringNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SendSubscriptionReminders implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected int $daysBeforeExpiry;

    public function __construct(int $daysBeforeExpiry = 7)
    {
        $this->daysBeforeExpiry = $daysBeforeExpiry;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        Log::info("Sending subscription reminders for {$this->daysBeforeExpiry} days before expiry...");

        // Get active subscriptions expiring within the specified days (withoutGlobalScopes car ce job tourne hors contexte HTTP)
        // Abonnements hebdomadaires (Stand) : rappel J-1 au lieu de J-7 (voir scopeNeedsReminder)
        $expiringSubscriptions = Subscription::withoutGlobalScopes()
            ->needsReminder($this->daysBeforeExpiry)
            ->with('restaurant.owner')
            ->get();

        foreach ($expiringSubscriptions as $subscription) {
            $this->sendReminder($subscription);
        }

        Log::info("Sent {$expiringSubscriptions->count()} subscription reminders.");
    }

    /**
     * Send reminder for a subscription
     */
    protected function sendReminder(Subscription $subscription): void
    {
        try {
            $restaurant = $subscription->restaurant;
            
            if (!$restaurant->owner) {
                return;
            }

            // Send notification
            $restaurant->owner->notify(new SubscriptionExpiringNotification($subscription));

            // + rappel WhatsApp (lien de paiement, alternative par transfert) — jamais bloquant
            app(\App\Services\SubscriptionReminderWhatsApp::class)->sendExpiring($subscription);

            // Mark reminder as sent
            $subscription->update(['reminder_sent_at' => now()]);

            Log::info("Sent reminder for restaurant: {$restaurant->name}", [
                'restaurant_id' => $restaurant->id,
                'days_remaining' => $subscription->days_remaining,
            ]);
        } catch (\Exception $e) {
            Log::error("Failed to send subscription reminder", [
                'subscription_id' => $subscription->id,
                'restaurant_id'   => $subscription->restaurant_id ?? null,
                'days_before'     => $this->daysBeforeExpiry,
                'error'           => $e->getMessage(),
                'trace'           => $e->getTraceAsString(),
            ]);
            // Exception intentionnellement avalee : les rappels sont traites independamment en boucle
        }
    }
}

