<?php

namespace App\Models;

use App\Enums\DeliveryStatus;
use App\Enums\OrderRejectionReason;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Models\RestaurantSpace;
use App\Models\Traits\BelongsToRestaurant;
use App\Models\Waiter;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Order extends Model
{
    use HasFactory, BelongsToRestaurant;

    protected $fillable = [
        'restaurant_id',
        'space_id',
        'waiter_id',
        'customer_id',
        'reference',
        'tracking_token',
        'customer_name',
        'customer_email',
        'customer_phone',
        'type',
        'source',
        'status',
        'subtotal',
        'delivery_fee',
        'discount_amount',
        'tax_amount',
        'service_fee',
        'platform_commission',
        'total',
        'delivery_address',
        'delivery_city',
        'delivery_latitude',
        'delivery_longitude',
        'delivery_instructions',
        'scheduled_at',
        'table_number',
        'payment_status',
        'payment_method',
        'payment_reference',
        'payment_metadata',
        'paid_at',
        'customer_notes',
        'internal_notes',
        'estimated_prep_time',
        'confirmed_at',
        'accepted_at',
        'prep_minutes',
        'preparing_at',
        'ready_at',
        'driver_assigned_at',
        'driver_search_at',
        'picked_up_at',
        'completed_at',
        'cancelled_at',
        'cancellation_reason',
        'rejected_at',
        'rejection_reason',
        'refund_status',
        'acceptance_reminder_level',
        'payout_status',
        'payout_at',
        'payout_reference',
    ];

    protected $casts = [
        'type' => OrderType::class,
        'status' => OrderStatus::class,
        'payment_status' => PaymentStatus::class,
        'subtotal' => 'integer',
        'delivery_fee' => 'integer',
        'discount_amount' => 'integer',
        'tax_amount' => 'integer',
        'service_fee' => 'integer',
        'total' => 'integer',
        'payment_metadata' => 'array',
        'scheduled_at' => 'datetime',
        'paid_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'accepted_at' => 'datetime',
        'preparing_at' => 'datetime',
        'ready_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'rejected_at' => 'datetime',
        'driver_search_at' => 'datetime',
        'payout_at' => 'datetime',
        'estimated_prep_time' => 'integer',
        'prep_minutes' => 'integer',
        'acceptance_reminder_level' => 'integer',
        'rejection_reason' => OrderRejectionReason::class,
    ];

    // =========================================================================
    // BOOT
    // =========================================================================

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($order) {
            if (empty($order->reference)) {
                $order->reference = static::generateReference();
            }
            if (empty($order->tracking_token)) {
                $order->tracking_token = static::generateTrackingToken();
            }

            // Plus aucun blocage de quota ici : une commande client n'est JAMAIS refusée pour
            // dépassement du quota mensuel. Le quota est « souple » (voir saved() ci-dessous).
        });

        // Quota souple : quand une commande devient payée/acceptée, on vérifie (en file d'attente)
        // si le restaurant franchit un palier (80 % / 100 %) pour le prévenir une fois par mois.
        static::saved(function (Order $order) {
            if (!$order->restaurant_id || $order->isPosOrder() || !$order->countsTowardQuota()) {
                return;
            }

            $previous = $order->wasRecentlyCreated ? null : $order->getRawOriginal('status');
            if ($previous !== null && in_array($previous, static::quotaStatusValues(), true)) {
                return; // déjà comptée (ex. payée → acceptée)
            }

            \App\Jobs\CheckOrderQuota::dispatch($order->restaurant_id)->afterCommit();
        });
    }

    // =========================================================================
    // QUOTA SOUPLE DE COMMANDES
    // =========================================================================

    /**
     * Statuts comptés dans le quota mensuel : commandes réellement payées/acceptées.
     */
    public static function quotaStatusValues(): array
    {
        return [
            OrderStatus::PAID->value,
            OrderStatus::CONFIRMED->value,
            OrderStatus::PREPARING->value,
            OrderStatus::READY->value,
            OrderStatus::DELIVERING->value,
            OrderStatus::COMPLETED->value,
        ];
    }

    /**
     * Commande saisie à la caisse (POS) : non comptée dans le quota.
     */
    public function isPosOrder(): bool
    {
        return str_starts_with((string) $this->reference, 'POS-');
    }

    public function countsTowardQuota(): bool
    {
        $status = $this->status instanceof OrderStatus ? $this->status->value : (string) $this->status;

        return in_array($status, static::quotaStatusValues(), true);
    }

    /**
     * Commandes du mois en cours comptées dans le quota souple
     * (hors brouillons, attentes de paiement, annulées/remboursées et commandes caisse POS).
     */
    public function scopeCountingTowardQuota($query)
    {
        return $query
            ->where('created_at', '>=', now()->startOfMonth())
            ->whereIn('status', static::quotaStatusValues())
            ->where('reference', 'not like', 'POS-%');
    }

    // =========================================================================
    // RELATIONSHIPS
    // =========================================================================

    public function space(): BelongsTo
    {
        return $this->belongsTo(RestaurantSpace::class, 'space_id');
    }

    public function waiter(): BelongsTo
    {
        return $this->belongsTo(Waiter::class, 'waiter_id');
    }

    /**
     * Client de l'app / du site (commandes plateforme). Sans cette relation, $order->customer
     * valait toujours null et le client ne recevait aucun push de suivi (CustomerPushService).
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function review(): HasOne
    {
        return $this->hasOne(Review::class);
    }

    public function commissionLog(): HasOne
    {
        return $this->hasOne(CommissionLog::class);
    }

    public function delivery(): HasOne
    {
        return $this->hasOne(Delivery::class);
    }

    // =========================================================================
    // SCOPES
    // =========================================================================

    public function scopeForSpace($query, ?int $spaceId)
    {
        if ($spaceId === null) return $query;
        return $query->where('space_id', $spaceId);
    }

    public function scopeForWaiter($query, ?int $waiterId)
    {
        if ($waiterId === null) return $query;
        return $query->where('waiter_id', $waiterId);
    }

    public function scopeStatus($query, OrderStatus $status)
    {
        return $query->where('status', $status);
    }

    public function scopeActive($query)
    {
        return $query->whereIn('status', [
            OrderStatus::PAID,
            OrderStatus::CONFIRMED,
            OrderStatus::PREPARING,
            OrderStatus::READY,
            OrderStatus::DELIVERING,
        ]);
    }

    /**
     * Commandes dont la course peut être proposée aux livreurs : acceptées par le restaurant
     * et arrivées à l'heure d'appel des livreurs (fin de préparation, voir driver_search_at).
     */
    public function scopeOpenToDrivers($query)
    {
        return $query
            ->whereIn('status', [
                OrderStatus::CONFIRMED->value,
                OrderStatus::PREPARING->value,
                OrderStatus::READY->value,
            ])
            ->where(fn ($q) => $q->whereNull('driver_search_at')->orWhere('driver_search_at', '<=', now()));
    }

    public function scopePending($query)
    {
        return $query->whereIn('status', [
            OrderStatus::DRAFT,
            OrderStatus::PENDING_PAYMENT,
        ]);
    }

    public function scopeCompleted($query)
    {
        return $query->where('status', OrderStatus::COMPLETED);
    }

    public function scopeCancelled($query)
    {
        return $query->where('status', OrderStatus::CANCELLED);
    }

    public function scopeToday($query)
    {
        return $query->whereDate('created_at', today());
    }

    public function scopeThisWeek($query)
    {
        return $query->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()]);
    }

    public function scopeThisMonth($query)
    {
        return $query->whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year);
    }

    public function scopePaid($query)
    {
        return $query->where('payment_status', PaymentStatus::COMPLETED);
    }

    public function scopeByType($query, OrderType $type)
    {
        return $query->where('type', $type);
    }

    public function scopeSearch($query, string $term)
    {
        return $query->where(function ($q) use ($term) {
            $q->where('reference', 'like', "%{$term}%")
              ->orWhere('customer_name', 'like', "%{$term}%")
              ->orWhere('customer_email', 'like', "%{$term}%")
              ->orWhere('customer_phone', 'like', "%{$term}%");
        });
    }

    /**
     * Orders valid for financial reporting.
     * Excludes: DRAFT, CANCELLED, REFUNDED.
     */
    public function scopeValidForReporting($query)
    {
        return $query->whereNotIn('status', [
            OrderStatus::DRAFT,
            OrderStatus::CANCELLED,
            OrderStatus::REFUNDED,
        ]);
    }

    /**
     * Orders that generated confirmed revenue (paid + not cancelled/refunded).
     */
    public function scopeRevenue($query)
    {
        return $query->where('payment_status', PaymentStatus::COMPLETED)
            ->whereNotIn('status', [
                OrderStatus::DRAFT,
                OrderStatus::CANCELLED,
                OrderStatus::REFUNDED,
            ]);
    }

    // =========================================================================
    // ACCESSORS
    // =========================================================================

    public function getFormattedTotalAttribute(): string
    {
        return number_format($this->total, 0, ',', ' ') . ' FCFA';
    }

    public function getFormattedSubtotalAttribute(): string
    {
        return number_format($this->subtotal, 0, ',', ' ') . ' FCFA';
    }

    public function getItemsCountAttribute(): int
    {
        return $this->items->sum('quantity');
    }

    public function getIsPaidAttribute(): bool
    {
        return $this->payment_status === PaymentStatus::COMPLETED;
    }

    public function getCanBeCancelledAttribute(): bool
    {
        return $this->status->canBeCancelled();
    }

    public function getCanBeEditedAttribute(): bool
    {
        return $this->status->canBeEdited();
    }

    public function getIsActiveAttribute(): bool
    {
        return $this->status->isActive();
    }

    public function getIsFinalAttribute(): bool
    {
        return $this->status->isFinal();
    }

    public function getEstimatedReadyAtAttribute(): ?\Carbon\Carbon
    {
        // Temps annoncé par le restaurant à l'acceptation, sinon l'estimation de la commande
        $minutes = $this->prep_minutes ?: $this->estimated_prep_time;
        $from = $this->accepted_at ?? $this->confirmed_at;

        if (!$minutes || !$from) {
            return null;
        }
        return $from->copy()->addMinutes($minutes);
    }

    // =========================================================================
    // METHODS
    // =========================================================================

    /**
     * Generate unique reference
     */
    public static function generateReference(): string
    {
        $prefix = 'CMD';
        $date = now()->format('ymd');
        $random = strtoupper(Str::random(4));
        
        return "{$prefix}-{$date}-{$random}";
    }

    /**
     * Generate unique tracking token (secure, unguessable)
     */
    public static function generateTrackingToken(): string
    {
        return Str::random(32);
    }

    private const SESSION_PLACED_ORDERS = 'customer_orders';

    /** Mémorise que ce navigateur a passé la commande (retours de paiement, suivi Jeko). */
    public static function rememberPlacedInSession(self $order): void
    {
        $ids = array_slice(array_unique([...session()->get(self::SESSION_PLACED_ORDERS, []), $order->id]), -20);
        session()->put(self::SESSION_PLACED_ORDERS, $ids);
    }

    public static function placedInThisSession(self $order): bool
    {
        return in_array($order->id, session()->get(self::SESSION_PLACED_ORDERS, []), true);
    }

    /**
     * Transition to new status
     */
    public function transitionTo(OrderStatus $newStatus): bool
    {
        if (!$this->status->canTransitionTo($newStatus)) {
            return false;
        }

        $oldStatus = $this->status->value;
        $isAcceptance = $this->status === OrderStatus::PAID && $newStatus === OrderStatus::CONFIRMED;
        $this->status = $newStatus;

        // Commande « à accepter » confirmée (bloc « À accepter », kanban, rush, cuisine, API) :
        // c'est l'acceptation du restaurant, avec le temps de préparation par défaut s'il n'en a pas choisi.
        if ($isAcceptance) {
            $this->accepted_at ??= now();
            $this->prep_minutes ??= (int) config('orders.acceptance.default_prep_minutes', 15);
            if ($this->needsPlatformDriver()) {
                $this->driver_search_at = now()->addMinutes($this->driverSearchDelayMinutes());
            }
        }

        // Set timestamps
        match ($newStatus) {
            OrderStatus::CONFIRMED => $this->confirmed_at = now(),
            OrderStatus::PREPARING => $this->preparing_at = now(),
            OrderStatus::READY => $this->ready_at = now(),
            OrderStatus::COMPLETED => $this->completed_at = now(),
            OrderStatus::CANCELLED => $this->cancelled_at = now(),
            default => null,
        };

        $saved = $this->save();

        if ($saved) {
            // Annulation depuis le tableau des commandes / la cuisine : la course suit
            if ($newStatus === OrderStatus::CANCELLED) {
                $this->cancelActiveDelivery($this->cancellation_reason);
            }

            // Acceptée : les livreurs seront appelés vers la fin de la préparation
            if ($isAcceptance) {
                $this->scheduleDriverSearch();

                // Payée via Jeko : le reversement au restaurant ne part qu'une fois la commande acceptée
                if ($this->payment_method === 'jeko' && $this->payout_status !== 'completed') {
                    \App\Jobs\ProcessJekoPayoutJob::dispatch($this)->afterCommit()->delay(now()->addMinutes(2));
                }
            }

            // Prête avant l'heure prévue : inutile d'attendre, on appelle les livreurs tout de suite
            if ($newStatus === OrderStatus::READY) {
                $this->callDriversNowIfStillWaiting();
            }

            \App\Events\OrderStatusChanged::dispatch($this, $oldStatus, $newStatus->value);
        }

        return $saved;
    }

    /**
     * Mark as paid
     */
    public function markAsPaid(array $paymentData = [], bool $announce = true): bool
    {
        $this->payment_status = PaymentStatus::COMPLETED;
        $this->payment_reference = $paymentData['reference'] ?? null;
        $this->payment_method = $paymentData['method'] ?? null;
        $this->payment_metadata = $paymentData['metadata'] ?? null;
        $this->paid_at = now();
        $this->status = OrderStatus::PAID;

        $saved = $this->save();

        if ($saved) {
            $this->deductDishStock();

            // Les livreurs ne sont plus appelés au paiement mais quand le restaurant accepte
            // la commande (transitionTo() → scheduleDriverSearch()).

            if ($announce) {
                $this->announceToRestaurant();
            }
        }

        return $saved;
    }

    /**
     * Signale une nouvelle commande au restaurant : rafraîchissement temps réel des écrans ouverts,
     * puis (en file d'attente) cloche, push sur ses appareils et WhatsApp.
     */
    public function announceToRestaurant(): void
    {
        // Diffusion immédiate : une panne du serveur temps réel ne doit pas bloquer la commande
        try {
            \App\Events\OrderCreated::dispatch($this);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('OrderCreated broadcast failed', [
                'order_id' => $this->id,
                'error'    => $e->getMessage(),
            ]);
        }

        \App\Jobs\AlertRestaurantNewOrder::dispatch($this->id)->afterCommit();

        // Relances tant que la commande n'est ni acceptée ni refusée (push, SMS, alerte admin)
        if ($this->isAwaitingAcceptance()) {
            \App\Jobs\RemindRestaurantPendingOrder::scheduleFirst($this);
        }
    }

    // =========================================================================
    // ACCEPTATION / REFUS PAR LE RESTAURANT
    // =========================================================================

    /**
     * Libellé du statut vu par le client (« Payée » n'a pas de sens pour une commande espèces
     * qui attend le restaurant).
     */
    public function customerStatusLabel(): string
    {
        return match (true) {
            $this->status === OrderStatus::PAID => 'En attente de confirmation du restaurant',
            $this->status === OrderStatus::CANCELLED && $this->rejection_reason !== null => 'Refusée par le restaurant',
            default => $this->status->label(),
        };
    }

    /**
     * Commande reçue qui attend la décision du restaurant (bloc « À accepter »).
     */
    public function isAwaitingAcceptance(): bool
    {
        return $this->status === OrderStatus::PAID;
    }

    /**
     * Début de l'attente : le paiement, ou la création pour une commande « espèces ».
     */
    public function acceptanceRequestedAt(): \Carbon\Carbon
    {
        return ($this->paid_at ?? $this->created_at ?? now())->copy();
    }

    /**
     * Payée en ligne (passerelle) : un refus impose un remboursement.
     */
    public function isPaidOnline(): bool
    {
        return $this->is_paid
            && !in_array($this->payment_method, [null, '', 'cash', 'cash_on_delivery', 'on_site'], true);
    }

    /**
     * Le restaurant accepte la commande avec un temps de préparation (minutes).
     * Retourne false si elle n'est plus à accepter (déjà acceptée ou refusée par quelqu'un d'autre).
     */
    public function accept(?int $prepMinutes = null): bool
    {
        $prepMinutes = $prepMinutes ?: (int) config('orders.acceptance.default_prep_minutes', 15);
        $prepMinutes = max(1, min(180, $prepMinutes));

        return DB::transaction(function () use ($prepMinutes) {
            if (!$this->lockAndRefreshAwaiting()) {
                return false;
            }

            $this->prep_minutes = $prepMinutes;
            $this->accepted_at = now();

            return $this->transitionTo(OrderStatus::CONFIRMED);
        });
    }

    /**
     * Le restaurant refuse la commande (motif obligatoire, précision libre).
     * Elle est annulée et le client prévenu ; payée en ligne : « remboursement à effectuer »
     * (manuel, pas de remboursement automatique) et super-admins alertés.
     */
    public function reject(OrderRejectionReason $reason, ?string $note = null): bool
    {
        $note = trim((string) $note) ?: null;

        $rejected = DB::transaction(function () use ($reason, $note) {
            if (!$this->lockAndRefreshAwaiting()) {
                return false;
            }

            $this->rejected_at = now();
            $this->rejection_reason = $reason;
            $this->cancellation_reason = $note ? "{$reason->label()} : {$note}" : $reason->label();
            if ($this->isPaidOnline()) {
                $this->refund_status = 'pending';
            }

            if (!$this->transitionTo(OrderStatus::CANCELLED)) {
                return false;
            }

            // Le stock retiré au paiement est remis en vente
            if ($this->is_paid) {
                $this->restoreDishStock();
            }

            return true;
        });

        if ($rejected && $this->refund_status === 'pending') {
            \Illuminate\Support\Facades\Notification::send(
                User::superAdmins()->get(),
                new \App\Notifications\Admin\RefundRequiredNotification($this),
            );
        }

        return $rejected;
    }

    /**
     * Verrouille la ligne et recharge la commande : deux personnes (tableau de bord et lien de
     * notification) peuvent répondre en même temps, une seule décision doit passer.
     */
    private function lockAndRefreshAwaiting(): bool
    {
        $fresh = $this->newQueryWithoutScopes()->whereKey($this->getKey())->lockForUpdate()->first();
        if (!$fresh) {
            return false;
        }

        $this->setRawAttributes($fresh->getAttributes(), true);

        return $this->isAwaitingAcceptance();
    }

    /**
     * Commande de la plateforme livrée par un livreur MenuPro.
     */
    public function needsPlatformDriver(): bool
    {
        return $this->source === 'platform_web'
            && $this->type === OrderType::DELIVERY
            && $this->delivery()->exists();
    }

    /**
     * Délai avant l'appel des livreurs : fin de préparation moins leur temps d'approche, au moins 1 min.
     */
    public function driverSearchDelayMinutes(): int
    {
        $prep = $this->prep_minutes ?: (int) config('orders.acceptance.default_prep_minutes', 15);

        return max(1, $prep - (int) config('orders.driver_lead_minutes', 10));
    }

    protected function scheduleDriverSearch(): void
    {
        $delivery = $this->delivery()->first();
        if (!$delivery || !$this->needsPlatformDriver()) {
            return;
        }

        \App\Jobs\AssignDriverJob::dispatch($delivery->id)
            ->delay($this->driver_search_at ?? now()->addMinutes($this->driverSearchDelayMinutes()))
            ->afterCommit();
    }

    protected function callDriversNowIfStillWaiting(): void
    {
        if (!$this->driver_search_at || $this->driver_search_at->lte(now())) {
            return;
        }

        $delivery = $this->delivery()->first();
        if (!$delivery || $delivery->status !== DeliveryStatus::PENDING || !$this->needsPlatformDriver()) {
            return;
        }

        $this->forceFill(['driver_search_at' => now()])->saveQuietly();
        \App\Jobs\AssignDriverJob::dispatch($delivery->id)->afterCommit();
    }

    protected function deductDishStock(): void
    {
        // loadMissing évite le N+1 : si items.dish n'est pas déjà chargé,
        // Laravel émet une seule requête par relation plutôt qu'une par item
        $this->loadMissing('items.dish');

        foreach ($this->items as $item) {
            if ($item->dish && $item->dish->track_stock) {
                $item->dish->decreaseStock($item->quantity);
            }
        }
    }

    /**
     * Mark order as refunded
     */
    public function markAsRefunded(array $refundData = []): bool
    {
        $this->payment_status = PaymentStatus::REFUNDED;
        $this->payment_metadata = array_merge(
            $this->payment_metadata ?? [],
            [
                'refunded_at' => now(),
                'refund_data' => $refundData,
            ]
        );
        
        return $this->save();
    }

    /**
     * Cancel order
     */
    public function cancel(string $reason = null): bool
    {
        if (!$this->can_be_cancelled) {
            return false;
        }

        $wasPaid = $this->is_paid;
        $paymentGateway = $this->payment_metadata['gateway'] ?? null;

        $this->status = OrderStatus::CANCELLED;
        $this->cancelled_at = now();
        $this->cancellation_reason = $reason;

        $saved = $this->save();

        if ($saved) {
            $this->cancelActiveDelivery($reason);
        }

        if ($saved && $wasPaid) {
            // Restore dish stock
            $this->restoreDishStock();

            // Initiate refund if paid via Jeko or Wave
            if (in_array($paymentGateway, ['jeko', 'wave'])) {
                // TODO: Implement automatic refund via gateway
                // For now, mark as refund needed for manual processing
                \Log::info('Refund needed for cancelled order', [
                    'order_id' => $this->id,
                    'amount' => $this->total,
                    'gateway' => $paymentGateway,
                    'customer' => $this->customer_phone,
                ]);
            }
        }

        return $saved;
    }

    /**
     * Commande annulée : annule la livraison en cours, libère le livreur et le prévient
     * (push « course annulée »). Sans effet s'il n'y a pas de course active.
     */
    public function cancelActiveDelivery(?string $reason = null): void
    {
        $activeDelivery = $this->delivery()
            ->whereIn('status', ['assigned', 'heading_to_restaurant', 'picked_up', 'delivering'])
            ->first();

        if (!$activeDelivery) {
            return;
        }

        $oldStatus = $activeDelivery->status instanceof \App\Enums\DeliveryStatus
            ? $activeDelivery->status->value
            : $activeDelivery->status;

        $activeDelivery->update([
            'status'              => \App\Enums\DeliveryStatus::CANCELLED->value,
            'cancelled_at'        => now(),
            'cancellation_reason' => $reason ? "Commande annulée : {$reason}" : 'Commande annulée par le restaurant.',
        ]);
        // Remettre le livreur disponible
        if ($activeDelivery->driver_id) {
            \App\Models\DeliveryDriver::where('id', $activeDelivery->driver_id)
                ->update(['is_available' => true]);
        }

        try {
            broadcast(new \App\Events\DeliveryStatusChanged(
                delivery:  $activeDelivery->fresh()->load(['order', 'driver', 'restaurant']),
                oldStatus: $oldStatus,
                newStatus: \App\Enums\DeliveryStatus::CANCELLED->value,
            ));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('DeliveryStatusChanged broadcast on cancel failed', ['error' => $e->getMessage()]);
        }

        \App\Notifications\DeliveryCancelledNotification::sendTo($activeDelivery->driver_id, $activeDelivery, $reason);
    }

    protected function restoreDishStock(): void
    {
        // loadMissing évite le N+1 : si items.dish n'est pas déjà chargé,
        // Laravel émet une seule requête par relation plutôt qu'une par item
        $this->loadMissing('items.dish');

        foreach ($this->items as $item) {
            if ($item->dish && $item->dish->track_stock) {
                $item->dish->increaseStock($item->quantity);
            }
        }
    }

    /**
     * Calculate totals from items
     */
    public function calculateTotals(): void
    {
        $this->subtotal = $this->items->sum('total_price');
        
        // Calculate tax
        $this->tax_amount = $this->calculateTax();
        
        // Calculate service fee
        $this->service_fee = $this->calculateServiceFee();
        
        $this->total = $this->subtotal 
            + $this->delivery_fee 
            - $this->discount_amount 
            + $this->tax_amount 
            + $this->service_fee;
    }

    /**
     * Calculate tax amount
     */
    public function calculateTax(): int
    {
        $restaurant = $this->restaurant;
        
        if (!$restaurant || !$restaurant->tax_rate || $restaurant->tax_rate <= 0) {
            return 0;
        }

        $baseAmount = $this->subtotal + $this->delivery_fee - $this->discount_amount;
        
        // If tax is included, extract it from the base amount
        if ($restaurant->tax_included) {
            $taxAmount = (int) round($baseAmount * ($restaurant->tax_rate / (100 + $restaurant->tax_rate)));
        } else {
            // Tax is added on top
            $taxAmount = (int) round($baseAmount * ($restaurant->tax_rate / 100));
        }
        
        return $taxAmount;
    }

    /**
     * Calculate service fee
     */
    public function calculateServiceFee(): int
    {
        $restaurant = $this->restaurant;
        
        if (!$restaurant || !$restaurant->service_fee_enabled) {
            return 0;
        }

        $baseAmount = $this->subtotal + $this->delivery_fee - $this->discount_amount;
        
        $feeAmount = 0;
        
        // Percentage fee
        if ($restaurant->service_fee_rate > 0) {
            $feeAmount += (int) round($baseAmount * ($restaurant->service_fee_rate / 100));
        }
        
        // Fixed fee
        if ($restaurant->service_fee_fixed > 0) {
            $feeAmount += $restaurant->service_fee_fixed;
        }
        
        return $feeAmount;
    }

    /**
     * Add item to order
     */
    public function addItem(Dish $dish, int $quantity = 1, array $options = [], string $instructions = null): OrderItem
    {
        $optionsPrice = 0;
        foreach ($options as $option) {
            $optionsPrice += $option['price_adjustment'] ?? 0;
        }

        $unitPrice = $dish->price + $optionsPrice;
        $totalPrice = $unitPrice * $quantity;

        $item = $this->items()->create([
            'dish_id' => $dish->id,
            'dish_name' => $dish->name,
            'unit_price' => $unitPrice,
            'quantity' => $quantity,
            'total_price' => $totalPrice,
            'selected_options' => $options,
            'options_price' => $optionsPrice,
            'special_instructions' => $instructions,
        ]);

        $this->calculateTotals();
        $this->save();

        return $item;
    }

    /**
     * Remove item from order
     */
    public function removeItem(OrderItem $item): bool
    {
        if (!$this->status->canBeModifiedByManager()) {
            return false;
        }

        $item->delete();
        $this->calculateTotals();
        $this->save();

        return true;
    }

    /**
     * Update item quantity in order
     */
    public function updateItem(OrderItem $item, int $quantity): bool
    {
        if (!$this->status->canBeModifiedByManager()) {
            return false;
        }

        if ($quantity <= 0) {
            return $this->removeItem($item);
        }

        return $item->updateQuantity($quantity);
    }

    /**
     * Check if order can be modified by manager
     */
    public function getCanBeModifiedByManagerAttribute(): bool
    {
        return $this->status->canBeModifiedByManager();
    }

    /**
     * Check if order can be modified by customer
     * Customers can modify until 5 minutes after payment OR before confirmation
     */
    public function canBeModifiedByCustomer(): bool
    {
        if (!$this->status->canBeModifiedByCustomer()) {
            return false;
        }

        // If paid, check if less than 5 minutes have passed
        if ($this->status === OrderStatus::PAID && $this->paid_at) {
            $minutesSincePayment = $this->paid_at->diffInMinutes(now());
            return $minutesSincePayment <= 5;
        }

        return true;
    }

    /**
     * Get remaining time for customer modification (in minutes)
     */
    public function getRemainingModificationTimeAttribute(): ?int
    {
        if ($this->status === OrderStatus::PAID && $this->paid_at) {
            $minutesSincePayment = $this->paid_at->diffInMinutes(now());
            $remaining = 5 - $minutesSincePayment;
            return max(0, $remaining);
        }

        return null;
    }
}

