<?php

namespace App\Http\Controllers\Webhook;

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessJekoPayoutJob;
use App\Models\Order;
use App\Models\Parcel;
use App\Models\Subscription;
use App\Services\Parcels\ParcelService;
use App\Services\JekoGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class JekoWebhookController extends Controller
{
    /** Statuts de paiement Jeko considérés comme réussis / échoués (en minuscules). */
    private const SUCCESS_STATUSES = ['success', 'successful', 'succeeded', 'completed', 'paid'];
    private const FAILURE_STATUSES = ['failed', 'failure', 'error', 'cancelled', 'canceled', 'expired', 'rejected', 'declined'];

    public function handle(Request $request): JsonResponse
    {
        $rawPayload = $request->getContent();
        // Header Jeko: "Jeko-Signature" (Laravel normalise en HTTP_JEKO_SIGNATURE)
        $signature  = $request->header('Jeko-Signature', '');

        // Le webhook secret est dans jeko_marketplace (pas jeko_normal)
        $gateway = app(JekoGateway::class)->forMarketplacePlatform();
        $valid = $gateway->verifyWebhookSignature($rawPayload, (string) $signature);

        $payload = json_decode($rawPayload, true) ?? [];
        $data    = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : $payload;

        if (!$valid) {
            // Diagnostic : un webhook rejeté ici laisse l'abonnement « En attente » pour toujours.
            // On journalise ce qui permet de trouver la cause, jamais le secret.
            try {
                $secretConfigured = $gateway->hasWebhookSecret();
            } catch (\Throwable) {
                $secretConfigured = null;
            }
            Log::channel('payments')->warning('Jeko webhook: invalid signature', [
                'signature_present' => $signature !== '',
                'signature_format'  => $signature === '' ? null : (preg_match('/^(sha256=)?[a-f0-9]{64}$/i', trim($signature)) ? 'hex' : 'autre'),
                'secret_configured' => $secretConfigured,
                'payload_bytes'     => strlen($rawPayload),
                'event'             => $payload['event'] ?? null,
                'status'            => $data['status'] ?? null,
                'reference'         => $this->referenceOf($data),
                'ip'                => $request->ip(),
            ]);
            return response()->json(['error' => 'Invalid signature'], 401);
        }

        // Log brut pour débogage (payload réel Jeko)
        Log::channel('payments')->debug('Jeko webhook raw payload', ['payload' => $payload]);

        $event = $payload['event'] ?? '';

        // Jeko envoie soit {event, data} soit la transaction directement à la racine
        if ($event !== 'transaction.completed' && empty($payload['transactionType']) && empty($data['transactionType'])) {
            Log::channel('payments')->info('Jeko webhook: événement ignoré', ['event' => $event, 'reference' => $this->referenceOf($data)]);
            return response()->json(['status' => 'ignored'], 200);
        }

        $status          = strtolower(trim((string) ($data['status'] ?? '')));
        $transactionType = strtolower(trim((string) ($data['transactionType'] ?? '')));

        Log::channel('payments')->info('Jeko webhook reçu', [
            'event'          => $event,
            'type'           => $transactionType,
            'status'         => $status,
            'reference'      => $this->referenceOf($data),
            'transaction_id' => $data['id'] ?? null,
        ]);

        if ($transactionType === 'payment') {
            // Statut normalisé : un libellé inattendu (« completed », « SUCCESS »…) ne doit ni
            // être pris pour un échec (abonnement annulé à tort) ni être perdu sans trace.
            if (in_array($status, self::SUCCESS_STATUSES, true)) {
                $this->handlePaymentSuccess($data);
            } elseif (in_array($status, self::FAILURE_STATUSES, true)) {
                $this->handlePaymentFailed($data);
            } else {
                // 'pending' & co : états intermédiaires — ne jamais marquer en échec
                Log::channel('payments')->info('Jeko webhook: statut non final ignoré', [
                    'status' => $status,
                    'reference' => $this->referenceOf($data),
                ]);
                return response()->json(['status' => 'ignored'], 200);
            }
        } elseif ($transactionType === 'transfer') {
            $this->handleTransferUpdate($data);
        }

        return response()->json(['status' => 'ok'], 200);
    }

    protected function handlePaymentSuccess(array $data): void
    {
        $transactionId = $data['id'] ?? null;
        // Reference dans transactionDetails OU apiTransactionableDetails (deux formats Jeko)
        $details       = $data['transactionDetails'] ?? $data['apiTransactionableDetails'] ?? [];
        $reference     = $details['reference'] ?? $data['storeReference'] ?? null;
        $paymentLinkId = $details['paymentLinkId'] ?? null;
        $orderToPayout = null;

        DB::transaction(function () use ($transactionId, $reference, $paymentLinkId, &$orderToPayout) {
            // ─── Order ────────────────────────────────────────────────────────
            $order = $this->findOrder($reference, $paymentLinkId);

            if ($order) {
                $order = Order::withoutGlobalScope('restaurant')
                    ->where('id', $order->id)
                    ->lockForUpdate()
                    ->first();

                if ($order && !$order->is_paid) {
                    $order->markAsPaid([
                        'method'    => 'jeko',
                        'reference' => $transactionId,
                        'metadata'  => ['jeko_transaction_id' => $transactionId],
                    ]);
                    $orderToPayout = $order;
                }
            }

            // ─── Colis ────────────────────────────────────────────────────────
            $parcel = $this->findParcel($reference, $paymentLinkId);
            if ($parcel) {
                $parcel = Parcel::whereKey($parcel->id)->lockForUpdate()->first();
                app(ParcelService::class)->markPaid($parcel, $transactionId);
            }

            // ─── Subscription ─────────────────────────────────────────────────
            $subscription = $this->findSubscription($reference, $paymentLinkId, $transactionId);

            if (!$order && !$parcel && !$subscription) {
                // Cause n°1 d'un abonnement payé resté « En attente » : la référence renvoyée
                // par Jeko ne correspond à rien chez nous.
                Log::channel('payments')->error('Jeko webhook: paiement réussi sans commande, colis ni abonnement correspondant', [
                    'reference'       => $reference,
                    'payment_link_id' => $paymentLinkId,
                    'transaction_id'  => $transactionId,
                ]);
            }

            if ($subscription) {
                $subscription = Subscription::withoutGlobalScope('restaurant')
                    ->where('id', $subscription->id)
                    ->lockForUpdate()
                    ->first();

                Log::channel('payments')->info('Jeko webhook: abonnement trouvé', [
                    'subscription_id' => $subscription?->id,
                    'restaurant_id'   => $subscription?->restaurant_id,
                    'status_before'   => $subscription?->status?->value,
                    'reference'       => $reference,
                ]);

                if ($subscription && $subscription->status !== SubscriptionStatus::ACTIVE) {
                    $this->traceWebhook($subscription, 'success', $transactionId);
                    // Paiement confirmé : abonnement payant, unique abonnement en cours du
                    // restaurant (anciens actifs/essais clôturés), restaurant débloqué.
                    // Période calculée maintenant : renouvellement anticipé = jours restants conservés.
                    $subscription->activateExclusively($subscription->paidPeriodAttributes() + [
                        'status'            => SubscriptionStatus::ACTIVE,
                        'is_trial'          => false,
                        'payment_method'    => 'jeko',
                        'payment_reference' => $transactionId ?: $subscription->payment_reference,
                        'paid_at'           => now(),
                    ]);
                }
            }
        });

        if ($orderToPayout) {
            // Marquer comme "en attente de reversement"
            $orderToPayout->payout_status = 'pending';
            $orderToPayout->save();
            // Délai de 10 minutes : laisse le temps à Jeko de créditer le solde avant le virement
            ProcessJekoPayoutJob::dispatch($orderToPayout)->delay(now()->addMinutes(10));
        }

        Log::channel('payments')->info('Jeko webhook transaction.completed (payment)', [
            'transaction_id' => $transactionId,
            'reference'      => $reference,
            'payment_link_id'=> $paymentLinkId,
        ]);
    }

    protected function handleTransferUpdate(array $data): void
    {
        // Les virements sont traités par polling dans ProcessJekoPayoutJob.
        // On logue simplement pour traçabilité.
        Log::channel('payments')->info('Jeko webhook transaction.completed (transfer)', [
            'transaction_id' => $data['id'] ?? null,
            'status'         => $data['status'] ?? null,
            'reference'      => $data['transactionDetails']['reference'] ?? null,
        ]);
    }

    protected function handlePaymentFailed(array $data): void
    {
        $details   = $data['transactionDetails'] ?? $data['apiTransactionableDetails'] ?? [];
        $reference = $details['reference'] ?? $data['storeReference'] ?? null;
        $paymentLinkId = $details['paymentLinkId'] ?? null;

        if (!$reference) {
            Log::channel('payments')->warning('Jeko webhook payment failed: no reference in payload');
            return;
        }

        DB::transaction(function () use ($reference, $paymentLinkId, $data) {
            // Order
            $order = $this->findOrder($reference, $paymentLinkId);
            if ($order) {
                $order = Order::withoutGlobalScope('restaurant')
                    ->where('id', $order->id)
                    ->lockForUpdate()
                    ->first();

                if ($order && $order->payment_status === PaymentStatus::PENDING) {
                    $order->update(['payment_status' => PaymentStatus::FAILED]);
                }
            }

            // Colis — paiement refusé : reste en attente, l'expéditeur peut relancer
            $parcel = $this->findParcel($reference, $paymentLinkId);
            if ($parcel) {
                $parcel = Parcel::whereKey($parcel->id)->lockForUpdate()->first();
                app(ParcelService::class)->markPaymentFailed($parcel);
            }

            // Subscription — paiement échoué : on l'annule pour que le restaurant puisse relancer
            // (l'enum n'a pas de statut FAILED : l'utiliser faisait planter le webhook)
            $subscription = $this->findSubscription($reference);
            if ($subscription) {
                $subscription = Subscription::withoutGlobalScope('restaurant')
                    ->where('id', $subscription->id)
                    ->lockForUpdate()
                    ->first();

                if ($subscription) {
                    $this->traceWebhook($subscription, (string) ($data['status'] ?? 'failed'), $data['id'] ?? null);
                }

                $currentReference = $subscription?->payment_metadata['jeko_reference'] ?? null;

                if ($subscription && $currentReference && $currentReference !== $reference) {
                    // Échec d'une ANCIENNE demande de paiement : le restaurant a relancé un
                    // paiement plus récent sur cet abonnement, qui reste en attente.
                    Log::channel('payments')->info('Jeko webhook: échec d\'une ancienne demande ignoré', [
                        'subscription_id' => $subscription->id,
                        'reference' => $reference,
                        'current_reference' => $currentReference,
                    ]);
                } elseif ($subscription && $subscription->status === SubscriptionStatus::PENDING) {
                    $subscription->update([
                        'status' => SubscriptionStatus::CANCELLED,
                        'payment_metadata' => array_merge($subscription->payment_metadata ?? [], [
                            'failed_at' => now()->toIso8601String(),
                            'failure_reason' => $data['failureReason'] ?? $data['errorMessage'] ?? $data['status'] ?? null,
                        ]),
                    ]);
                }
            }
        });

        Log::channel('payments')->warning('Jeko webhook payment failed', ['reference' => $reference]);
    }

    protected function findOrder(?string $reference, ?string $paymentLinkId = null): ?Order
    {
        // 1. Via storeReference format ORDER-{id}-{ts}
        if ($reference && preg_match('/^ORDER-(\d+)-/', $reference, $matches)) {
            return Order::withoutGlobalScope('restaurant')->find($matches[1]);
        }

        // 2. Via paymentLinkId stocké dans payment_metadata
        if ($paymentLinkId) {
            $order = Order::withoutGlobalScope('restaurant')
                ->where('payment_metadata->jeko_link_id', $paymentLinkId)
                ->first();
            if ($order) return $order;
        }

        // 3. Via payment_reference
        if ($reference) {
            return Order::withoutGlobalScope('restaurant')
                ->where('payment_reference', $reference)
                ->first();
        }

        return null;
    }

    protected function findParcel(?string $reference, ?string $paymentLinkId = null): ?Parcel
    {
        // 1. Via storeReference format PARCEL-{id}-{ts}
        if ($reference && preg_match('/^PARCEL-(\d+)-/', $reference, $matches)) {
            return Parcel::find($matches[1]);
        }

        // 2. Via l'identifiant du lien de paiement
        if ($paymentLinkId) {
            return Parcel::where('payment_link_id', $paymentLinkId)->first();
        }

        return null;
    }

    protected function findSubscription(?string $reference, ?string $paymentLinkId = null, ?string $transactionId = null): ?Subscription
    {
        // 1. Via storeReference format SUB-{id}-{ts}
        if ($reference && preg_match('/^SUB-(\d+)-/', $reference, $matches)) {
            return Subscription::withoutGlobalScope('restaurant')->find($matches[1]);
        }

        // 2. Via la référence envoyée à Jeko (payment_metadata.jeko_reference)
        if ($reference) {
            $subscription = Subscription::withoutGlobalScope('restaurant')
                ->where('payment_metadata->jeko_reference', $reference)
                ->first();
            if ($subscription) {
                return $subscription;
            }
        }

        // 3. Via payment_reference = identifiant de la demande de paiement Jeko (stocké à
        //    l'initiation) : certains webhooks ne renvoient que cet identifiant.
        $candidates = array_values(array_filter([$reference, $paymentLinkId, $transactionId]));
        if ($candidates) {
            return Subscription::withoutGlobalScope('restaurant')
                ->whereIn('payment_reference', $candidates)
                ->first();
        }

        return null;
    }

    /** Référence marchande d'un payload Jeko (deux formats possibles). */
    private function referenceOf(array $data): ?string
    {
        $details = $data['transactionDetails'] ?? $data['apiTransactionableDetails'] ?? [];

        return $details['reference'] ?? $data['storeReference'] ?? $data['reference'] ?? null;
    }

    /**
     * Trace du dernier webhook reçu sur l'abonnement (diagnostic admin : « Jeko a-t-il
     * prévenu ? »). Le save() est fait par l'appelant (activation / annulation) ou ici.
     */
    private function traceWebhook(Subscription $subscription, string $status, ?string $transactionId): void
    {
        $subscription->payment_metadata = array_merge($subscription->payment_metadata ?? [], [
            'webhook_received_at' => now()->toIso8601String(),
            'webhook_status' => $status,
            'jeko_transaction_id' => $transactionId,
        ]);
        $subscription->save();
    }
}
