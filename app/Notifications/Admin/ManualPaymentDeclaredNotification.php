<?php

namespace App\Notifications\Admin;

use App\Models\Subscription;
use App\Notifications\Channels\PushChannel;
use Illuminate\Notifications\Notification;

/**
 * Un commerçant a déclaré un paiement manuel (Wave / Orange Money) : à vérifier puis valider
 * depuis la fiche de l'abonnement.
 */
class ManualPaymentDeclaredNotification extends Notification
{
    public function __construct(
        protected Subscription $subscription
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', PushChannel::class];
    }

    public function toPush(object $notifiable): array
    {
        return [
            'title' => "🧾 Paiement manuel à valider : {$this->amount()} F",
            'body'  => ($this->subscription->restaurant?->name ?? 'Un commerce') . ' — ' . $this->operatorLine(),
            'data'  => [
                'type'            => 'manual_payment_declared',
                'subscription_id' => (string) $this->subscription->id,
            ],
            'link' => route('super-admin.subscriptions.show', $this->subscription),
            'tag'  => 'manual-payment-' . $this->subscription->id,
        ];
    }

    public function toArray(object $notifiable): array
    {
        $restaurant = $this->subscription->restaurant;

        return [
            'type' => 'manual_payment_declared',
            'subscription_id' => $this->subscription->id,
            'restaurant_id' => $restaurant?->id,
            'restaurant_name' => $restaurant?->name ?? 'N/A',
            'amount' => $this->subscription->amount_paid,
            'message' => "Paiement manuel à valider : {$this->amount()} F de " . ($restaurant?->name ?? 'N/A') . " ({$this->operatorLine()})",
            'url' => route('super-admin.subscriptions.show', $this->subscription),
        ];
    }

    private function amount(): string
    {
        return number_format((int) $this->subscription->amount_paid, 0, ',', ' ');
    }

    private function operatorLine(): string
    {
        $manual = $this->subscription->payment_metadata['manual'] ?? [];
        $operator = \App\Services\ManualSubscriptionPayment::OPERATORS[$manual['operator'] ?? ''] ?? 'Mobile Money';

        return trim($operator . ' · réf. ' . ($manual['transaction_ref'] ?? '?'));
    }
}
