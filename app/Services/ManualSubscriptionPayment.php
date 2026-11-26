<?php

namespace App\Services;

use App\Enums\SubscriptionStatus;
use App\Enums\UserRole;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\Admin\ManualPaymentDeclaredNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Paiement manuel d'un abonnement (Wave / Orange Money vers le numéro MenuPro), solution de
 * secours quand le paiement Jeko n'aboutit pas.
 *
 *  1. Le commerçant transfère le montant puis DÉCLARE son transfert (opérateur, numéro payeur,
 *     référence de la transaction) : l'abonnement reste « En attente », les super admins sont
 *     prévenus (cloche + push).
 *  2. Un super admin vérifie la réception puis VALIDE : activation identique à un paiement
 *     Jeko (Subscription::activateExclusively, période calculée à la validation) — ou REFUSE
 *     la déclaration (l'abonnement reste en attente, le commerçant peut corriger).
 *
 * Trace dans payment_metadata.manual : {operator, payer_phone, transaction_ref, status
 * (declared|validated|rejected), declared_at, validated_by, validated_at, reject_reason}.
 */
class ManualSubscriptionPayment
{
    public const OPERATORS = [
        'wave' => 'Wave',
        'orange_money' => 'Orange Money',
    ];

    /** @return array<string, array{label: string, number: string}> opérateurs configurés */
    public function receivingAccounts(): array
    {
        $accounts = [];
        foreach (self::OPERATORS as $key => $label) {
            $number = trim((string) config("support.manual_payment.{$key}", ''));
            if ($number !== '') {
                $accounts[$key] = ['label' => $label, 'number' => $number];
            }
        }

        return $accounts;
    }

    public function isAvailable(): bool
    {
        return $this->receivingAccounts() !== [];
    }

    public function holder(): string
    {
        return (string) config('support.manual_payment.holder', 'MenuPro');
    }

    /** Référence à mettre dans le motif du transfert. */
    public static function transferReference(Subscription $subscription): string
    {
        return 'MP-' . $subscription->id;
    }

    public function declare(Subscription $subscription, string $operator, string $payerPhone, string $transactionRef): void
    {
        $subscription->update(['payment_metadata' => array_merge($subscription->payment_metadata ?? [], [
            'manual' => [
                'operator' => $operator,
                'payer_phone' => $payerPhone,
                'transaction_ref' => $transactionRef,
                'status' => 'declared',
                'declared_at' => now()->toIso8601String(),
            ],
        ])]);

        Log::channel('payments')->info('Abonnement : paiement manuel déclaré', [
            'subscription_id' => $subscription->id,
            'restaurant_id' => $subscription->restaurant_id,
            'amount' => $subscription->amount_paid,
            'operator' => $operator,
            'transaction_ref' => $transactionRef,
        ]);

        User::where('role', UserRole::SUPER_ADMIN)->get()
            ->each(fn (User $admin) => $admin->notify(new ManualPaymentDeclaredNotification($subscription)));
    }

    /**
     * Valide l'encaissement. Possible sur un abonnement en attente, ou annulé par un échec Jeko
     * (le commerçant a ensuite payé par transfert).
     */
    public function validate(Subscription $subscription, User $admin, ?string $transactionRef = null): Subscription
    {
        if (!$this->canValidate($subscription)) {
            throw new \DomainException('Seul un abonnement en attente de paiement peut être validé.');
        }

        DB::transaction(function () use ($subscription, $admin, $transactionRef) {
            $manual = $subscription->payment_metadata['manual'] ?? [];
            $reference = trim((string) ($transactionRef ?: ($manual['transaction_ref'] ?? '')))
                ?: self::transferReference($subscription);
            $operator = $manual['operator'] ?? null;

            // payment_reference renseignée : compté comme encaissé (LedgerService, métriques)
            $subscription->activateExclusively($subscription->paidPeriodAttributes() + [
                'status' => SubscriptionStatus::ACTIVE,
                'is_trial' => false,
                'payment_method' => $operator ? 'manual_' . $operator : 'manual',
                'payment_reference' => $reference,
                'paid_at' => now(),
                'payment_metadata' => array_merge($subscription->payment_metadata ?? [], [
                    'manual' => array_merge($manual, [
                        'transaction_ref' => $reference,
                        'status' => 'validated',
                        'validated_by' => $admin->id,
                        'validated_at' => now()->toIso8601String(),
                    ]),
                ]),
            ]);
        });

        Log::channel('payments')->info('Abonnement : paiement manuel validé', [
            'subscription_id' => $subscription->id,
            'restaurant_id' => $subscription->restaurant_id,
            'amount' => $subscription->amount_paid,
            'admin_id' => $admin->id,
            'ends_at' => $subscription->ends_at?->toIso8601String(),
        ]);

        return $subscription;
    }

    public function reject(Subscription $subscription, User $admin, ?string $reason = null): void
    {
        $manual = $subscription->payment_metadata['manual'] ?? [];

        $subscription->update(['payment_metadata' => array_merge($subscription->payment_metadata ?? [], [
            'manual' => array_merge($manual, [
                'status' => 'rejected',
                'reject_reason' => $reason,
                'rejected_by' => $admin->id,
                'rejected_at' => now()->toIso8601String(),
            ]),
        ])]);

        Log::channel('payments')->warning('Abonnement : paiement manuel refusé', [
            'subscription_id' => $subscription->id,
            'restaurant_id' => $subscription->restaurant_id,
            'admin_id' => $admin->id,
            'reason' => $reason,
        ]);
    }

    public function canValidate(Subscription $subscription): bool
    {
        return in_array($subscription->status, [SubscriptionStatus::PENDING, SubscriptionStatus::CANCELLED], true)
            && (int) $subscription->amount_paid > 0;
    }

    public static function isDeclared(Subscription $subscription): bool
    {
        return ($subscription->payment_metadata['manual']['status'] ?? null) === 'declared';
    }
}
