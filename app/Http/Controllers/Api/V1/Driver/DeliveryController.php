<?php

namespace App\Http\Controllers\Api\V1\Driver;

use App\Enums\DeliveryStatus;
use App\Enums\OrderStatus;
use App\Events\DeliveryStatusChanged;
use App\Events\DriverLocationUpdated;
use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\DeliveryDriver;
use App\Models\DriverEarning;
use App\Models\Order;
use App\Notifications\DriverProgressNotification;
use App\Services\DriverAssignmentService;
use App\Services\GeocodingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Support\StorageUrl;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DeliveryController extends Controller
{
    public function __construct(
        private DriverAssignmentService $assignment,
        private GeocodingService $geo,
    ) {}

    /**
     * Mettre le livreur en ligne ou hors ligne.
     */
    public function setStatus(Request $request): JsonResponse
    {
        $data = $request->validate([
            'online' => 'required|boolean',
        ]);

        $driver = $request->user()->deliveryDriver;
        $driver->update(['is_available' => $data['online']]);

        return response()->json([
            'is_available' => $driver->is_available,
            'message'      => $data['online'] ? 'Vous êtes en ligne.' : 'Vous êtes hors ligne.',
        ]);
    }

    /**
     * Mettre à jour la position GPS du livreur.
     */
    public function updateLocation(Request $request): JsonResponse
    {
        $data = $request->validate([
            'latitude'  => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'accuracy'  => 'nullable|numeric|min:0',
            'speed'     => 'nullable|numeric|min:0',
            'heading'   => 'nullable|numeric|between:0,360',
        ]);

        $driver = $request->user()->deliveryDriver;
        $driver->updateLocation((float) $data['latitude'], (float) $data['longitude'], $data);

        // Si une livraison active, mettre à jour la position et broadcaster
        $activeDelivery = $driver->activeDelivery();
        if ($activeDelivery) {
            $activeDelivery->update([
                'driver_latitude'    => $data['latitude'],
                'driver_longitude'   => $data['longitude'],
                'driver_location_at' => now(),
            ]);

            try {
                broadcast(new DriverLocationUpdated(
                    deliveryId: $activeDelivery->id,
                    latitude:   (float) $data['latitude'],
                    longitude:  (float) $data['longitude'],
                    driverName: $driver->name,
                    status:     $activeDelivery->status,
                ));
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('DriverLocationUpdated broadcast failed', ['error' => $e->getMessage()]);
            }
        }

        return response()->json(['message' => 'Position mise à jour.']);
    }

    /**
     * Courses disponibles dans la zone du livreur.
     */
    public function pendingOrders(Request $request): JsonResponse
    {
        $driver = $request->user()->deliveryDriver;

        // Un livreur ne peut voir les courses que s'il est disponible
        if (!$driver->is_available) {
            return response()->json(['data' => [], 'message' => 'Passez en ligne pour voir les courses.']);
        }

        // Courses en attente dans la même ville : commandes acceptées par le restaurant dont
        // l'heure d'appel des livreurs (fin de préparation) est arrivée
        $deliveries = Delivery::where('status', DeliveryStatus::PENDING->value)
            ->whereHas('order', fn($q) => $q->openToDrivers())
            ->whereHas('restaurant', fn($q) => $q->where('city', $driver->city))
            ->with(['order', 'restaurant'])
            ->latest()
            ->get()
            ->map(fn($d) => $this->formatDeliveryForDriver($d, $driver));

        return response()->json(['data' => $deliveries]);
    }

    /**
     * Accepter une course.
     */
    public function accept(Request $request, int $deliveryId): JsonResponse
    {
        $driver = $request->user()->deliveryDriver;

        if (!$driver->is_available) {
            return response()->json(['message' => 'Vous n\'êtes pas disponible.'], 422);
        }

        // Une seule course à la fois : un colis en cours bloque aussi l'acceptation d'un repas
        if ($driver->activeDelivery() || $driver->activeParcel()) {
            return response()->json(['message' => 'Vous avez déjà une course en cours.'], 422);
        }

        // lockForUpdate() dans la transaction pour éviter que 2 livreurs acceptent simultanément
        $accepted = DB::transaction(function () use ($driver, $deliveryId) {
            $delivery = Delivery::where('status', DeliveryStatus::PENDING->value)
                ->lockForUpdate()
                ->find($deliveryId);

            if (!$delivery) {
                return null; // Course déjà prise par un autre livreur
            }

            $delivery->update([
                'driver_id'   => $driver->id,
                'status'      => DeliveryStatus::ASSIGNED->value,
                'assigned_at' => now(),
            ]);

            $driver->update(['is_available' => false]);
            $delivery->order->update(['driver_assigned_at' => now()]);

            return $delivery;
        });

        if (!$accepted) {
            return response()->json(['message' => 'Cette course a déjà été prise par un autre livreur.'], 409);
        }

        DriverProgressNotification::sendFor($accepted->fresh(['order', 'driver', 'restaurant']), DriverProgressNotification::ACCEPTED);

        return response()->json([
            'message' => 'Course acceptée.',
            'data'    => $this->formatDeliveryDetail($accepted->fresh()->load(['order.items', 'restaurant'])),
        ]);
    }

    /**
     * Refuser une course assignée automatiquement.
     */
    public function decline(Request $request, int $deliveryId): JsonResponse
    {
        $driver   = $request->user()->deliveryDriver;

        // Refus depuis la liste (pending) OU refus après assignation automatique (assigned)
        $delivery = Delivery::whereIn('status', [
                DeliveryStatus::PENDING->value,
                DeliveryStatus::ASSIGNED->value,
            ])
            ->where(function ($q) use ($driver) {
                $q->where('driver_id', $driver->id)
                  ->orWhereNull('driver_id'); // pending = pas encore assigné
            })
            ->findOrFail($deliveryId);

        if ($delivery->status === DeliveryStatus::ASSIGNED && $delivery->driver_id === $driver->id) {
            $this->assignment->unassign($delivery, 'Refus livreur');
        }
        // Pour une course pending, on ne fait rien côté DB — on retire juste du cache local

        return response()->json(['message' => 'Course ignorée.']);
    }

    /**
     * Mettre à jour le statut d'une course en cours.
     * Transitions autorisées :
     *   assigned → heading_to_restaurant → picked_up → delivering → delivered
     */
    public function updateDeliveryStatus(Request $request, int $deliveryId): JsonResponse
    {
        $data = $request->validate([
            'status' => 'required|in:heading_to_restaurant,picked_up,delivering,delivered',
        ]);

        $driver   = $request->user()->deliveryDriver;
        $delivery = Delivery::where('driver_id', $driver->id)
            ->whereIn('status', ['assigned', 'heading_to_restaurant', 'picked_up', 'delivering'])
            ->findOrFail($deliveryId);

        $newStatus = DeliveryStatus::from($data['status']);

        $this->validateStatusTransition($delivery, $newStatus);

        // $delivery->status est casté en enum par le modèle — extraire la valeur string
        $oldStatus = $delivery->status instanceof DeliveryStatus
            ? $delivery->status->value
            : (string) $delivery->status;

        DB::transaction(function () use ($delivery, $newStatus, $driver) {
            $updates = ['status' => $newStatus->value];

            if ($newStatus === DeliveryStatus::PICKED_UP) {
                $updates['picked_up_at'] = now();
                $delivery->order->update(['picked_up_at' => now()]);
            }

            if ($newStatus === DeliveryStatus::DELIVERING) {
                $order = $delivery->order;
                if ($order->status === OrderStatus::READY || $order->status->value === 'ready') {
                    $order->update(['status' => OrderStatus::DELIVERING->value]);
                }
            }

            if ($newStatus === DeliveryStatus::DELIVERED) {
                $updates['delivered_at'] = now();
                $delivery->order->update([
                    'status'       => OrderStatus::COMPLETED->value,
                    'completed_at' => now(),
                ]);
                $delivery->update($updates);
                $this->assignment->completeDelivery($delivery->fresh());
                return;
            }

            $delivery->update($updates);
        });

        try {
            broadcast(new DeliveryStatusChanged(
                delivery:  $delivery->fresh()->load(['order', 'driver', 'restaurant']),
                oldStatus: $oldStatus,
                newStatus: $data['status'],
            ));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('DeliveryStatusChanged broadcast failed', ['error' => $e->getMessage()]);
        }

        if ($newStatus === DeliveryStatus::PICKED_UP) {
            DriverProgressNotification::sendFor($delivery->fresh(['order', 'driver', 'restaurant']), DriverProgressNotification::PICKED_UP);
        }

        return response()->json([
            'message' => DeliveryStatus::from($data['status'])->label(),
            'data'    => $this->formatDeliveryDetail($delivery->fresh()->load(['order.items', 'restaurant'])),
        ]);
    }

    /**
     * Détail de la course active du livreur.
     */
    public function activeDelivery(Request $request): JsonResponse
    {
        $driver  = $request->user()->deliveryDriver;
        $delivery = $driver->activeDelivery();

        if (!$delivery) {
            return response()->json(['data' => null, 'message' => 'Aucune course en cours.']);
        }

        return response()->json(['data' => $this->formatDeliveryDetail($delivery->load(['order', 'restaurant']))]);
    }

    /**
     * Le livreur confirme avoir collecté l'argent cash auprès du client.
     * Crée une dette envers le restaurant et marque la commande comme payée.
     */
    public function confirmCashCollected(Request $request, int $deliveryId): JsonResponse
    {
        $data = $request->validate(['amount_collected' => 'required|integer|min:1']);
        $driver = $request->user()->deliveryDriver;
        $amountCollected = (int) $data['amount_collected'];

        $result = DB::transaction(function () use ($driver, $deliveryId, $amountCollected) {
            // Lock the row to prevent concurrent duplicate processing
            $delivery = \App\Models\Delivery::where('driver_id', $driver->id)
                ->whereIn('status', ['delivering', 'delivered'])
                ->lockForUpdate()
                ->find($deliveryId);

            if (!$delivery) {
                return ['error' => 'Course introuvable.', 'status' => 404];
            }

            $order = $delivery->order;

            if ($order->payment_method !== 'cash_on_delivery') {
                return ['error' => 'Cette commande n\'est pas en paiement cash.', 'status' => 422];
            }

            if ($delivery->cash_collected) {
                return ['error' => 'La collecte a déjà été confirmée.', 'status' => 422];
            }

            // La dette envers le restaurant = total de la commande MOINS les frais de livraison (qui restent au livreur).
            // On utilise order->total et delivery_fee de la commande, pas le montant déclaré par le livreur,
            // pour éviter que le livreur puisse diminuer sa propre dette en déclarant un montant inférieur.
            $amountOwed = max(0, (int) $order->total - (int) $order->delivery_fee);

            $delivery->update([
                'cash_collected'              => true,
                'cash_collected_amount_xof'   => $amountCollected,
                'cash_owed_to_restaurant_xof' => $amountOwed,
            ]);

            if ($amountOwed > 0) {
                // Livreur doit reverser la différence au restaurant
                $order->update([
                    'payment_status' => \App\Enums\PaymentStatus::COMPLETED,
                    'paid_at'        => now(),
                    'payout_status'  => 'cash_pending',
                ]);

                \App\Models\DriverCashDebt::create([
                    'driver_id'     => $driver->id,
                    'restaurant_id' => $order->restaurant_id,
                    'order_id'      => $order->id,
                    'delivery_id'   => $delivery->id,
                    'amount_xof'    => $amountOwed,
                    'status'        => 'pending',
                ]);
            } else {
                // Montant exact — pas de reversement nécessaire, créditer directement
                $order->update([
                    'payment_status' => \App\Enums\PaymentStatus::COMPLETED,
                    'paid_at'        => now(),
                    'payout_status'  => 'completed',
                ]);

                $gross       = (int) $order->delivery_fee;
                $platformCut = (int) round($gross * \App\Services\DriverAssignmentService::PLATFORM_CUT_RATE);
                $net         = $gross - $platformCut;

                if ($gross > 0) {
                    \App\Models\DriverEarning::create([
                        'driver_id'    => $driver->id,
                        'order_id'     => $order->id,
                        'delivery_id'  => $delivery->id,
                        'gross_amount' => $gross,
                        'platform_cut' => $platformCut,
                        'net_amount'   => $net,
                        'status'       => 'available',
                    ]);

                    \App\Models\DeliveryDriver::where('id', $driver->id)
                        ->increment('total_earnings_xof', $net);
                }
            }

            return ['success' => true, 'amount_owed' => $amountOwed, 'restaurant' => $order->restaurant->name ?? ''];
        });

        // Log AFTER transaction committed (not inside)
        if (isset($result['error'])) {
            return response()->json(['error' => $result['error']], $result['status']);
        }

        Log::channel('payments')->info('Driver confirmed cash collected', [
            'driver_id'        => $driver->id,
            'delivery_id'      => $deliveryId,
            'amount_collected' => $amountCollected,
            'amount_owed'      => $result['amount_owed'],
        ]);

        return response()->json([
            'message'     => 'Collecte confirmée.',
            'amount_owed' => $result['amount_owed'],
            'restaurant'  => $result['restaurant'],
        ]);
    }

    // -------------------------------------------------------------------------

    private function validateStatusTransition(Delivery $delivery, DeliveryStatus $new): void
    {
        // status peut être un enum (cast modèle) ou une string
        $current = $delivery->status instanceof DeliveryStatus
            ? $delivery->status
            : DeliveryStatus::from($delivery->status);

        $allowed = [
            DeliveryStatus::ASSIGNED->value              => DeliveryStatus::HEADING_TO_RESTAURANT,
            DeliveryStatus::HEADING_TO_RESTAURANT->value => DeliveryStatus::PICKED_UP,
            DeliveryStatus::PICKED_UP->value             => DeliveryStatus::DELIVERING,
            DeliveryStatus::DELIVERING->value            => DeliveryStatus::DELIVERED,
        ];

        if (!isset($allowed[$current->value]) || $allowed[$current->value] !== $new) {
            abort(422, "Transition '{$current->value}' → '{$new->value}' non autorisée.");
        }
    }

    private function formatDeliveryForDriver(Delivery $delivery, DeliveryDriver $driver): array
    {
        $pickupLat = (float) $delivery->pickup_latitude;
        $pickupLng = (float) $delivery->pickup_longitude;
        $driverLat = (float) $driver->latitude;
        $driverLng = (float) $driver->longitude;

        $distToPickup = ($driverLat && $driverLng)
            ? round($this->geo->distanceKm($driverLat, $driverLng, $pickupLat, $pickupLng), 1)
            : null;

        $order = $delivery->order;
        $items = $order->items->map(fn($i) => [
            'name'     => $i->dish_name,
            'quantity' => $i->quantity,
        ])->values()->toArray();

        return [
            'id'     => $delivery->id,
            'status' => $delivery->status instanceof \App\Enums\DeliveryStatus
                ? $delivery->status->value
                : $delivery->status,
            'order'  => [
                'reference'             => $order->reference ?? '',
                'delivery_address'      => $delivery->delivery_address,
                'delivery_phone'        => $delivery->delivery_phone,
                'delivery_instructions' => $delivery->delivery_instructions,
                'delivery_latitude'     => $delivery->delivery_latitude,
                'delivery_longitude'    => $delivery->delivery_longitude,
                'total'                 => $order->total ?? 0,
                'payment_method'        => $order->payment_method ?? '',
                'items'                 => $items,
                'restaurant' => [
                    'name'      => $delivery->restaurant->name ?? '',
                    'address'   => $delivery->restaurant->address ?? '',
                    'latitude'  => $pickupLat,
                    'longitude' => $pickupLng,
                    'phone'     => $delivery->restaurant->phone ?? null,
                    'logo_url'  => StorageUrl::url($delivery->restaurant->logo_path),
                ],
            ],
            'distance_km'             => $distToPickup,
            'estimated_minutes'       => $delivery->estimated_minutes,
            'driver_earning_estimate' => (int) round(($order->delivery_fee ?? 0) * 0.80),
            'assigned_at'             => $delivery->assigned_at?->toIso8601String(),
            'created_at'              => $delivery->created_at->toIso8601String(),
        ];
    }

    /**
     * Upload photo de preuve de livraison
     */
    public function uploadProof(Request $request, int $deliveryId): JsonResponse
    {
        $data = $request->validate([
            'photo' => 'required|image|max:5120', // 5MB max
        ]);

        $driver = $request->user()->deliveryDriver;
        $delivery = Delivery::where('driver_id', $driver->id)
            ->whereIn('status', ['delivering', 'delivered'])
            ->findOrFail($deliveryId);

        $path = $request->file('photo')->store('delivery-proofs', 'public');

        $delivery->update(['proof_photo_path' => $path]);

        return response()->json([
            'message'   => 'Photo enregistrée.',
            'photo_url' => StorageUrl::url($path),
        ]);
    }

    /**
     * Vérifier code client avant livraison
     */
    public function verifyCode(Request $request, int $deliveryId): JsonResponse
    {
        $data = $request->validate([
            'code' => 'required|digits:4',
        ]);

        $driver = $request->user()->deliveryDriver;
        $delivery = Delivery::where('driver_id', $driver->id)
            ->whereIn('status', ['delivering'])
            ->findOrFail($deliveryId);

        $order = $delivery->order;

        // Si pas de code défini, on accepte n'importe quel code (rétrocompatibilité)
        if (!$order->verification_code) {
            return response()->json(['message' => 'Code vérifié (aucun code requis).']);
        }

        // Code à 4 chiffres : 5 essais par livraison et par quart d'heure (sinon devinable en
        // quelques minutes), comme la remise des colis (parcels.handover_max_attempts)
        $limiterKey = 'delivery-code:' . $delivery->id;
        if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($limiterKey, 5)) {
            $minutes = (int) ceil(\Illuminate\Support\Facades\RateLimiter::availableIn($limiterKey) / 60);

            return response()->json([
                'message' => "Trop d'essais. Réessayez dans {$minutes} min ou contactez le support MenuPro.",
            ], 429);
        }

        if (!hash_equals((string) $order->verification_code, (string) $data['code'])) {
            \Illuminate\Support\Facades\RateLimiter::hit($limiterKey, 15 * 60);

            return response()->json(['message' => 'Code incorrect.'], 422);
        }

        \Illuminate\Support\Facades\RateLimiter::clear($limiterKey);

        return response()->json(['message' => 'Code vérifié.']);
    }

    /**
     * Signaler un problème durant la livraison
     */
    public function reportIssue(Request $request, int $deliveryId): JsonResponse
    {
        $data = $request->validate([
            'issue_type'    => 'required|in:client_absent,address_not_found,order_refused,order_damaged,accident,restaurant_closed,order_not_ready,items_missing,order_cancelled_by_restaurant',
            'issue_details' => 'nullable|string|max:500',
        ]);

        $driver = $request->user()->deliveryDriver;
        $delivery = Delivery::where('driver_id', $driver->id)
            ->findOrFail($deliveryId);

        \App\Models\DeliveryIssue::create([
            'delivery_id'   => $delivery->id,
            'driver_id'     => $driver->id,
            'issue_type'    => $data['issue_type'],
            'issue_details' => $data['issue_details'] ?? null,
            'reported_at'   => now(),
        ]);

        Log::info('Delivery issue reported', [
            'delivery_id' => $delivery->id,
            'driver_id'   => $driver->id,
            'issue_type'  => $data['issue_type'],
        ]);

        return response()->json(['message' => 'Problème signalé.']);
    }

    /**
     * Annuler une livraison en cours (après acceptation)
     */
    public function cancel(Request $request, int $deliveryId): JsonResponse
    {
        $data = $request->validate([
            'reason' => 'required|string|max:500',
        ]);

        $driver = $request->user()->deliveryDriver;
        $delivery = Delivery::where('driver_id', $driver->id)
            ->whereIn('status', ['assigned', 'heading_to_restaurant', 'picked_up'])
            ->findOrFail($deliveryId);

        $this->assignment->cancelDelivery($delivery, $data['reason'], 'driver');

        Log::warning('Delivery cancelled by driver', [
            'delivery_id' => $delivery->id,
            'driver_id'   => $driver->id,
            'reason'      => $data['reason'],
        ]);

        return response()->json(['message' => 'Course annulée.']);
    }

    /**
     * Historique complet des courses (terminées + annulées)
     */
    public function history(Request $request): JsonResponse
    {
        $driver = $request->user()->deliveryDriver;

        $deliveries = Delivery::where('driver_id', $driver->id)
            ->whereIn('status', [DeliveryStatus::DELIVERED->value, DeliveryStatus::CANCELLED->value])
            ->with(['order.items', 'restaurant'])
            ->latest('updated_at')
            ->paginate(20);

        return response()->json([
            'data' => $deliveries->map(function ($delivery) use ($driver) {
                $order = $delivery->order;
                $statusValue = $delivery->status instanceof DeliveryStatus
                    ? $delivery->status->value
                    : $delivery->status;

                // Récupérer le gain associé
                $earning = DriverEarning::where('driver_id', $driver->id)
                    ->where('delivery_id', $delivery->id)
                    ->first();

                return [
                    'id'         => $delivery->id,
                    'status'     => $statusValue,
                    'order_ref'  => $order->reference ?? '',
                    'restaurant' => [
                        'name'     => $delivery->restaurant->name ?? '',
                        'address'  => $delivery->restaurant->address ?? '',
                        'logo_url' => StorageUrl::url($delivery->restaurant->logo_path),
                    ],
                    'customer' => [
                        'address' => $delivery->delivery_address,
                        'phone'   => $delivery->delivery_phone,
                    ],
                    'earning' => [
                        'gross_amount' => $earning?->gross_amount ?? 0,
                        'net_amount'   => $earning?->net_amount ?? 0,
                        'status'       => $earning?->status ?? null,
                    ],
                    'delivered_at'        => $delivery->delivered_at?->toIso8601String(),
                    'cancelled_at'        => $delivery->cancelled_at?->toIso8601String(),
                    'cancellation_reason' => $delivery->cancellation_reason,
                    'cancelled_by'        => $delivery->cancelled_by,
                    'created_at'          => $delivery->created_at->toIso8601String(),
                ];
            }),
            'meta' => [
                'current_page' => $deliveries->currentPage(),
                'last_page'    => $deliveries->lastPage(),
                'per_page'     => $deliveries->perPage(),
                'total'        => $deliveries->total(),
            ],
        ]);
    }

    // -------------------------------------------------------------------------

    private function formatDeliveryDetail(Delivery $delivery): array
    {
        $order = $delivery->order;
        $statusValue = $delivery->status instanceof DeliveryStatus
            ? $delivery->status->value
            : $delivery->status;

        $items = $order->items->map(fn($i) => [
            'name'     => $i->dish_name,
            'quantity' => $i->quantity,
        ])->values()->toArray();

        $orderStatusValue = $order->status instanceof \App\Enums\OrderStatus
            ? $order->status->value
            : $order->status;

        return [
            'id'     => $delivery->id,
            'status' => $statusValue,
            'order_status'    => $orderStatusValue,
            'tracking_token'  => $order->tracking_token,
            'order'  => [
                'reference'             => $order->reference ?? '',
                'delivery_address'      => $delivery->delivery_address,
                'delivery_phone'        => $delivery->delivery_phone,
                'delivery_instructions' => $delivery->delivery_instructions,
                'delivery_latitude'     => (float) $delivery->delivery_latitude,
                'delivery_longitude'    => (float) $delivery->delivery_longitude,
                'total'                 => $order->total ?? 0,
                'payment_method'        => $order->payment_method ?? '',
                'items'                 => $items,
                'restaurant' => [
                    'name'      => $delivery->restaurant->name ?? '',
                    'address'   => $delivery->restaurant->address ?? '',
                    'latitude'  => (float) $delivery->pickup_latitude,
                    'longitude' => (float) $delivery->pickup_longitude,
                    'phone'     => $delivery->restaurant->phone ?? null,
                    'logo_url'  => StorageUrl::url($delivery->restaurant->logo_path),
                ],
            ],
            'distance_km'             => null,
            'estimated_minutes'       => $delivery->estimated_minutes,
            'driver_earning_estimate' => (int) round(($order->delivery_fee ?? 0) * 0.80),
            'assigned_at'             => $delivery->assigned_at,
            'picked_up_at'            => $delivery->picked_up_at,
            'delivered_at'            => $delivery->delivered_at,
        ];
    }
}
