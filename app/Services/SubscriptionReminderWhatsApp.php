<?php

namespace App\Services;

use App\Models\Subscription;
use App\Support\Days;
use Illuminate\Support\Facades\Log;

/**
 * Rappel WhatsApp avant la fin d'un essai ou d'un abonnement, en plus de l'e-mail / la cloche.
 * Beaucoup de commerçants ne lisent pas leurs e-mails : le message donne le lien de paiement,
 * le montant et l'alternative par transfert Wave / Orange Money.
 *
 * Envoyé par SendSubscriptionReminders (abonnements) et ProcessTrialExpiration (essais).
 * Sans WhatsApp configuré, WhatsAppService journalise et renvoie false : rien ne casse.
 */
class SubscriptionReminderWhatsApp
{
    public function __construct(
        protected WhatsAppService $whatsApp,
        protected ManualSubscriptionPayment $manualPayment,
    ) {}

    public function sendExpiring(Subscription $subscription, ?int $daysLeft = null): bool
    {
        $restaurant = $subscription->restaurant;
        $phone = $restaurant?->phone ?: $restaurant?->owner?->phone;

        if (!$restaurant || !$phone || !$subscription->ends_at) {
            return false;
        }

        try {
            $sent = $this->whatsApp->send($phone, $this->message($subscription, $daysLeft ?? Days::left($subscription->ends_at)));
        } catch (\Throwable $e) {
            Log::warning('Rappel WhatsApp d\'abonnement non envoyé', [
                'subscription_id' => $subscription->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        Log::info('Rappel WhatsApp d\'abonnement', [
            'subscription_id' => $subscription->id,
            'restaurant_id' => $restaurant->id,
            'days_left' => $daysLeft,
            'sent' => $sent,
        ]);

        return $sent;
    }

    public function message(Subscription $subscription, int $daysLeft): string
    {
        $restaurant = $subscription->restaurant;
        $what = $subscription->isTrial()
            ? 'Votre essai gratuit MenuPro'
            : 'Votre abonnement MenuPro ' . ($subscription->plan?->name ?? '');
        $when = match (true) {
            $daysLeft <= 0 => "se termine *aujourd'hui*",
            $daysLeft === 1 => 'se termine *demain*',
            default => "se termine dans *{$daysLeft} jours*",
        };

        $lines = [
            "⏰ *{$restaurant->name}*",
            '',
            trim($what) . " {$when} (le {$subscription->ends_at->format('d/m/Y')}).",
            "Sans renouvellement, vos clients ne pourront plus commander en ligne.",
            '',
            "👉 Renouvelez en 1 minute par Mobile Money (Wave, Orange, MTN, Moov) :",
            route('restaurant.subscription'),
        ];

        if ($accounts = $this->manualPayment->receivingAccounts()) {
            $numbers = collect($accounts)->map(fn ($a) => "{$a['label']} {$a['number']}")->implode(' ou ');
            $lines[] = '';
            $lines[] = "Le paiement en ligne ne passe pas ? Envoyez le montant par {$numbers}, puis déclarez le transfert sur la même page.";
        }

        $support = preg_replace('/\D/', '', (string) config('support.floating_whatsapp', ''));
        if ($support) {
            $lines[] = '';
            $lines[] = "Besoin d'aide ? https://wa.me/{$support}";
        }

        return implode("\n", $lines);
    }
}
