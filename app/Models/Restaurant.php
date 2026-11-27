<?php

namespace App\Models;

use App\Enums\RestaurantStatus;
use App\Enums\SubscriptionStatus;
use App\Models\CommandoAgent;
use App\Models\JekoSubMerchant;
use App\Models\Traits\HasSlug;
use App\Support\BusinessType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

class Restaurant extends Model
{
    use HasFactory, HasSlug, SoftDeletes;

    protected $fillable = [
        'name',
        'type',
        'company_name',
        'rccm',
        'rccm_document_path',
        'referred_by_agent_id',
        'slug',
        'email',
        'phone',
        'description',
        'address',
        'city',
        'postal_code',
        'latitude',
        'longitude',
        'status',
        'validated_at',
        'suspended_at',
        'suspension_reason',
        'current_plan_id',
        'subscription_ends_at',
        'locked_price', // Prix mensuel garanti (anciens abonnés), prioritaire au renouvellement
        'orders_blocked',
        'logo_path',
        'banner_path',
        'primary_color',
        'secondary_color',
        'currency',
        'timezone',
        'opening_hours',
        'min_order_amount',
        'delivery_fee',
        'delivery_radius_km',
        'tax_rate',
        'tax_included',
        'tax_name',
        'service_fee_rate',
        'service_fee_fixed',
        'service_fee_enabled',
        'estimated_prep_time',
        'number_of_tables',
        'reservations_enabled',
        'lygos_api_key',
        'lygos_api_secret',
        'lygos_enabled',
        'settings',
        'verified_at',
        'verified_by',
        'delivery_enabled',
        'delivery_zones',
        'cash_on_delivery',
        'tagline',
        'wave_merchant_id',
        'wave_business_phone',
        'wave_business_enabled',
        'kitchen_token',
        'staff_token',
        'waiter_token',
        'is_demo',
        'referred_by_user_id',
        'qr_campaign_id',
        'platform_category',
        'is_on_platform',
        'setup_fee_paid_at', // frais d'installation réglés (offre clé en main)
        'platform_commission_rate',
    ];

    protected $casts = [
        'status' => RestaurantStatus::class,
        'validated_at' => 'datetime',
        'suspended_at' => 'datetime',
        'subscription_ends_at' => 'datetime',
        'orders_blocked' => 'boolean',
        'is_on_platform' => 'boolean',
        'setup_fee_paid_at' => 'datetime',
        'opening_hours' => 'array',
        'min_order_amount' => 'integer',
        'delivery_fee' => 'integer',
        'delivery_radius_km' => 'integer',
        'tax_rate' => 'decimal:2',
        'tax_included' => 'boolean',
        'service_fee_rate' => 'decimal:2',
        'service_fee_fixed' => 'integer',
        'service_fee_enabled' => 'boolean',
        'estimated_prep_time' => 'integer',
        'number_of_tables' => 'integer',
        'reservations_enabled' => 'boolean',
        'lygos_enabled' => 'boolean',
        'settings' => 'array',
        'verified_at' => 'datetime',
        'delivery_enabled' => 'boolean',
        'cash_on_delivery' => 'boolean',
        'is_demo' => 'boolean',
        'locked_price' => 'integer',
    ];

    /**
     * Plan offert pendant l'essai (mémorisé pour la durée de vie de l'instance).
     */
    protected ?Plan $trialPlanCache = null;
    protected bool $trialPlanResolved = false;

    protected $hidden = [
        'lygos_api_key',
        'lygos_api_secret',
    ];

    // =========================================================================
    // BOOT — auto-génère le kitchen_token à la création
    // =========================================================================

    protected static function booted(): void
    {
        static::creating(function (Restaurant $restaurant) {
            if (empty($restaurant->kitchen_token)) {
                $restaurant->kitchen_token = \Illuminate\Support\Str::random(48);
            }
        });

        // Variantes de noms de ville du filtre de l'app (scopeInCity) : à jour tout de suite
        static::saved(function (Restaurant $restaurant) {
            if ($restaurant->wasRecentlyCreated || $restaurant->wasChanged('city')) {
                \Illuminate\Support\Facades\Cache::forget('restaurants:city-variants');
            }
        });
    }

    // =========================================================================
    // RELATIONSHIPS
    // =========================================================================

    public function currentPlan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'current_plan_id');
    }

    public function referredByAgent(): BelongsTo
    {
        return $this->belongsTo(CommandoAgent::class, 'referred_by_agent_id');
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function activeSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class)
            ->whereIn('status', [SubscriptionStatus::ACTIVE, SubscriptionStatus::TRIAL])
            ->latest();
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * Personnel à prévenir des événements de service (commandes, appels, livreurs) :
     * administrateurs et employés du restaurant.
     */
    public function staffToAlert(): \Illuminate\Database\Eloquent\Collection
    {
        return $this->users()
            ->whereIn('role', [\App\Enums\UserRole::RESTAURANT_ADMIN, \App\Enums\UserRole::EMPLOYEE])
            ->get();
    }

    public function owner(): HasOne
    {
        return $this->hasOne(User::class)
            ->where('role', 'restaurant_admin')
            ->oldest();
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    public function dishes(): HasMany
    {
        return $this->hasMany(Dish::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function deliveryDrivers(): HasMany
    {
        return $this->hasMany(DeliveryDriver::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }

    public function ingredients(): HasMany
    {
        return $this->hasMany(Ingredient::class);
    }

    public function ingredientCategories(): HasMany
    {
        return $this->hasMany(IngredientCategory::class);
    }

    public function suppliers(): HasMany
    {
        return $this->hasMany(Supplier::class);
    }

    public function promoCodes(): HasMany
    {
        return $this->hasMany(PromoCode::class);
    }

    public function activityLogs(): HasMany
    {
        return $this->hasMany(ActivityLog::class);
    }

    public function notificationSettings(): HasOne
    {
        return $this->hasOne(NotificationSetting::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    public function commissionLogs(): HasMany
    {
        return $this->hasMany(CommissionLog::class);
    }

    public function wallet(): HasOne
    {
        return $this->hasOne(RestaurantWallet::class);
    }

    public function spaces(): HasMany
    {
        return $this->hasMany(RestaurantSpace::class)->orderBy('sort_order');
    }

    public function waiters(): HasMany
    {
        return $this->hasMany(Waiter::class)->orderBy('name');
    }

    public function jekoSubMerchant(): HasOne
    {
        return $this->hasOne(JekoSubMerchant::class);
    }

    public function hasJekoIntegrated(): bool
    {
        return $this->jekoSubMerchant?->isIntegrated() ?? false;
    }

    // =========================================================================
    // SCOPES
    // =========================================================================

    public function scopeActive($query)
    {
        return $query->where('status', RestaurantStatus::ACTIVE);
    }

    public function scopePending($query)
    {
        return $query->where('status', RestaurantStatus::PENDING);
    }

    public function scopeSuspended($query)
    {
        return $query->where('status', RestaurantStatus::SUSPENDED);
    }

    public function scopeExpired($query)
    {
        return $query->where('status', RestaurantStatus::EXPIRED);
    }

    public function scopeNotDemo($query)
    {
        return $query->where('is_demo', false);
    }

    public function scopeDemo($query)
    {
        return $query->where('is_demo', true);
    }

    /**
     * Commerces montrables au public (sitemap, vitrine « Déjà en ligne », app.menupro.ci) :
     * actifs, hors démo et hors commerces de test (config vitrine.hidden_restaurant_slugs),
     * avec au moins un plat actif.
     */
    public function scopeShowcasable($query)
    {
        return $query->where('status', RestaurantStatus::ACTIVE)
            ->where('is_demo', false)
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->whereNotIn('slug', config('vitrine.hidden_restaurant_slugs', []))
            ->whereHas('dishes', fn ($q) => $q->where('is_active', true));
    }

    /**
     * Nom de ville comparable : sans accents, minuscules, tirets et espaces multiples
     * normalisés (« San-Pédro » = « san pedro » = « SAN PEDRO »).
     */
    public static function normalizeCity(?string $city): string
    {
        $ascii = \Illuminate\Support\Str::ascii((string) $city);

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower($ascii)));
    }

    /**
     * Commerces d'une ville, insensible à la casse, aux accents et aux tirets (filtre de
     * l'app client). Indépendant de la collation de la base : on résout les variantes
     * réellement saisies par les commerçants, puis on filtre dessus (index utilisable).
     */
    public function scopeInCity($query, ?string $city)
    {
        $target = self::normalizeCity($city);
        if ($target === '') {
            return $query;
        }

        $variants = \Illuminate\Support\Facades\Cache::remember('restaurants:city-variants', 60, fn () => static::query()
            ->whereNotNull('city')->where('city', '!=', '')
            ->distinct()->pluck('city')->all());

        $matching = array_values(array_filter($variants, fn ($c) => self::normalizeCity($c) === $target));

        return $matching ? $query->whereIn('city', $matching) : $query->whereRaw('1 = 0');
    }

    /** Libellés des états réels d'abonnement (back-office). */
    public const BILLING_STATES = [
        'trial' => 'Essai',
        'paid' => 'Payé',
        'expired' => 'Expiré',
        'blocked' => 'Bloqué',
        'pending' => 'En attente de validation',
    ];

    /**
     * Filtre SQL sur l'état réel (même définition que billingStatus() et PlatformMetrics) :
     *  - pending : inscription pas encore validée ;
     *  - blocked : suspendu par l'admin ;
     *  - paid    : abonnement payant (non-essai) encore valide ;
     *  - trial   : essai encore valide, sans abonnement payant valide ;
     *  - expired : ni essai ni abonnement valide (restaurants.status peut rester « active »).
     */
    public function scopeBillingState($query, string $state)
    {
        $valid = fn ($q) => $q->withoutGlobalScope('restaurant')
            ->whereIn('status', [SubscriptionStatus::ACTIVE, SubscriptionStatus::TRIAL])
            ->where('ends_at', '>', now());
        $validPaid = fn ($q) => $valid($q)
            ->where('status', SubscriptionStatus::ACTIVE)
            ->where('is_trial', false);
        $live = fn ($q) => $q->whereNotIn('status', [RestaurantStatus::PENDING, RestaurantStatus::SUSPENDED]);

        return match ($state) {
            'pending' => $query->where('status', RestaurantStatus::PENDING),
            'blocked' => $query->where('status', RestaurantStatus::SUSPENDED),
            'paid' => $live($query)->whereHas('subscriptions', $validPaid),
            'trial' => $live($query)->whereHas('subscriptions', $valid)->whereDoesntHave('subscriptions', $validPaid),
            'expired' => $live($query)->whereDoesntHave('subscriptions', $valid),
            default => $query,
        };
    }

    public function scopeCanAcceptOrders($query)
    {
        return $query->where('status', RestaurantStatus::ACTIVE)
            ->where('orders_blocked', false);
    }

    public function scopeExpiringWithinDays($query, int $days)
    {
        return $query->where('subscription_ends_at', '<=', now()->addDays($days))
            ->where('subscription_ends_at', '>', now());
    }

    public function scopeOfType($query, string $type)
    {
        return $query->where('type', $type);
    }

    /**
     * Filtre par famille de commerce : 'boutique'/'shop' → boutiques, 'restaurant'/'food' →
     * tous les types alimentaires ; toute autre valeur connue → type exact.
     */
    public function scopeOfBusinessType($query, string $type)
    {
        $kind = match ($type) {
            'boutique', BusinessType::KIND_SHOP => BusinessType::KIND_SHOP,
            'restaurant', BusinessType::KIND_FOOD => BusinessType::KIND_FOOD,
            default => null,
        };

        if ($kind === null) {
            return $query->where('type', $type);
        }

        $values = BusinessType::valuesOfKind($kind);

        // Anciennes lignes sans type (NULL) = restaurant
        return $kind === BusinessType::KIND_FOOD
            ? $query->where(fn ($q) => $q->whereIn('type', $values)->orWhereNull('type'))
            : $query->whereIn('type', $values);
    }

    // =========================================================================
    // TYPE DE COMMERCE
    // =========================================================================

    /** Boutique (articles non alimentaires, épicerie de détail…) plutôt que restauration. */
    public function isShop(): bool
    {
        return BusinessType::isShop($this->type);
    }

    /** Famille du commerce : 'food' | 'shop'. */
    public function businessKind(): string
    {
        return BusinessType::kindOf($this->type);
    }

    /** Libellé du type (« Maquis », « Boutique »…). */
    public function getBusinessLabelAttribute(): string
    {
        return BusinessType::labelOf($this->type);
    }

    /** Vocabulaire adapté au commerce : $restaurant->term('dishes') → « Plats » / « Articles ». */
    public function term(string $key): string
    {
        return BusinessType::label($key, $this);
    }

    // =========================================================================
    // ACCESSORS
    // =========================================================================

    public function getLogoUrlAttribute(): ?string
    {
        if (!$this->logo_path) {
            return null;
        }
        return Storage::url($this->logo_path);
    }

    public function getBannerUrlAttribute(): ?string
    {
        if (!$this->banner_path) {
            return null;
        }
        return Storage::url($this->banner_path);
    }

    public function getIsActiveAttribute(): bool
    {
        return $this->status === RestaurantStatus::ACTIVE;
    }

    public function getCanAcceptOrdersAttribute(): bool
    {
        return $this->status->canAcceptOrders() && !$this->orders_blocked;
    }

    public function isOnTrial(): bool
    {
        $subscription = $this->activeSubscription;

        return $subscription?->status === \App\Enums\SubscriptionStatus::TRIAL
            && ($subscription->ends_at === null || $subscription->ends_at->isFuture());
    }

    /**
     * Plan dont les fonctions et limites s'appliquent MAINTENANT :
     * pendant l'essai, le plan d'essai (Pro, config('plans.trial_plan_slug')) ;
     * sinon le plan souscrit (current_plan_id).
     *
     * Le plan choisi à l'inscription reste current_plan_id : c'est celui qui sera payé à la fin de l'essai.
     */
    public function effectivePlan(): ?Plan
    {
        if (!$this->trialPlanResolved) {
            $this->trialPlanResolved = true;

            if ($this->isOnTrial()) {
                $this->trialPlanCache = Plan::where('slug', config('plans.trial_plan_slug', 'pro'))->first();
            }
        }

        return $this->trialPlanCache ?? $this->currentPlan;
    }

    /**
     * Taux de commission plateforme (%) des commandes livrées via MenuPro — SEUL point de calcul.
     *
     * Dépend du plan au moment de la commande (12 % par défaut, 10 % Pro/Gold et pendant l'essai Pro).
     * Un taux négocié saisi par l'admin (restaurants.platform_commission_rate différent du taux par
     * défaut de 12 %) reste prioritaire.
     */
    /**
     * Frais d'installation dus au prochain paiement sur ce plan (offre clé en main) :
     * le montant du plan, une seule fois. 0 si le plan n'en a pas, si l'installation est
     * déjà réglée, ou si le commerce a déjà payé un abonnement (anciens clients).
     */
    public function setupFeeDueFor(Plan $plan): int
    {
        $fee = (int) ($plan->setup_fee ?? 0);
        if ($fee <= 0 || $this->setup_fee_paid_at !== null) {
            return 0;
        }

        $alreadyPaid = Subscription::withoutGlobalScopes()
            ->where('restaurant_id', $this->id)
            ->whereIn('status', [SubscriptionStatus::ACTIVE, SubscriptionStatus::EXPIRED])
            ->where('is_trial', false)
            ->where('amount_paid', '>', 0)
            ->where(fn ($q) => $q->whereNotNull('paid_at')->orWhereNotNull('payment_reference'))
            ->exists();

        return $alreadyPaid ? 0 : $fee;
    }

    public function platformCommissionRate(): float
    {
        $default = (float) config('plans.commission.default_rate', 12.0);
        $negotiated = $this->platform_commission_rate !== null ? (float) $this->platform_commission_rate : null;

        if ($negotiated !== null && abs($negotiated - $default) > 0.001) {
            return $negotiated;
        }

        return $this->effectivePlan()?->commissionRate() ?? $default;
    }

    /**
     * Prix mensuel verrouillé applicable à ce plan (anciens abonnés conservant leur tarif),
     * uniquement pour un renouvellement sur le plan actuel du restaurant.
     */
    public function lockedPriceFor(Plan $plan): ?int
    {
        if ($this->locked_price === null || (int) $this->current_plan_id !== (int) $plan->id) {
            return null;
        }

        // « Tant qu'ils restent abonnés » : perdu si l'abonnement a expiré depuis plus de N jours
        // (tolérance pour un renouvellement Mobile Money un peu tardif).
        $graceDays = (int) config('plans.locked_price_grace_days', 7);
        if ($this->subscription_ends_at && $this->subscription_ends_at->lt(now()->subDays($graceDays))) {
            return null;
        }

        // Jamais plus cher que le tarif public du moment
        return min((int) $this->locked_price, (int) $plan->price);
    }

    public function getIsSubscriptionExpiredAttribute(): bool
    {
        return $this->subscription_ends_at && $this->subscription_ends_at->isPast();
    }

    public function getDaysUntilExpirationAttribute(): ?int
    {
        if (!$this->subscription_ends_at) {
            return null;
        }
        return \App\Support\Days::left($this->subscription_ends_at);
    }

    /** Fin de la période de grâce des commandes après l'échéance (null si pas d'échéance). */
    public function orderGraceEndsAt(): ?\Carbon\Carbon
    {
        return $this->subscription_ends_at?->copy()->addDays((int) config('plans.order_grace_days', 3));
    }

    /**
     * Essai / abonnement échu depuis moins de N jours (plans.order_grace_days) et pas encore
     * renouvelé : les commandes passent, le commerçant voit « abonnement à renouveler ».
     */
    public function isInOrderGracePeriod(): bool
    {
        if (!$this->subscription_ends_at || $this->subscription_ends_at->isFuture()) {
            return false;
        }

        $hasValid = Subscription::withoutGlobalScopes()
            ->where('restaurant_id', $this->id)
            ->whereIn('status', [SubscriptionStatus::ACTIVE, SubscriptionStatus::TRIAL])
            ->where('ends_at', '>', now())
            ->exists();

        return !$hasValid && $this->orderGraceEndsAt()->isFuture();
    }

    /**
     * État réel affiché dans le back-office (et non restaurants.status, qui reste « active »
     * après la fin d'un essai ou d'un abonnement). Même définition que scopeBillingState().
     * Charger la relation subscriptions au préalable pour une liste (sinon 1 requête).
     *
     * @return array{key: string, label: string, detail: ?string}
     */
    public function billingStatus(): array
    {
        $state = fn (string $key, ?string $detail = null) => ['key' => $key, 'label' => self::BILLING_STATES[$key], 'detail' => $detail];

        if ($this->status === RestaurantStatus::PENDING) {
            return $state('pending');
        }

        $subscriptions = $this->relationLoaded('subscriptions')
            ? $this->subscriptions
            : $this->subscriptions()->withoutGlobalScope('restaurant')->get();

        $pendingPayment = $subscriptions
            ->filter(fn ($s) => $s->status === SubscriptionStatus::PENDING && (int) $s->amount_paid > 0)
            ->sortByDesc('id')
            ->first();
        $notes = $pendingPayment
            ? ['paiement en attente : ' . number_format((int) $pendingPayment->amount_paid, 0, ',', ' ') . ' F']
            : [];

        if ($this->status === RestaurantStatus::SUSPENDED) {
            return $state('blocked', implode(' · ', array_merge(['suspendu par l\'admin'], $notes)));
        }

        $valid = $subscriptions
            ->filter(fn ($s) => in_array($s->status, [SubscriptionStatus::ACTIVE, SubscriptionStatus::TRIAL], true)
                && $s->ends_at && $s->ends_at->isFuture());
        $paid = $valid->filter(fn ($s) => $s->status === SubscriptionStatus::ACTIVE && !$s->is_trial)
            ->sortByDesc(fn ($s) => $s->ends_at->getTimestamp())->first();
        $current = $paid ?? $valid->sortByDesc(fn ($s) => $s->ends_at->getTimestamp())->first();

        if ($current) {
            if ($this->orders_blocked) {
                $notes[] = 'commandes bloquées';
            }

            return $state($paid ? 'paid' : 'trial', implode(' · ', array_merge(
                ["jusqu'au " . $current->ends_at->format('d/m/Y')],
                $notes
            )));
        }

        $lastEnd = $subscriptions->filter(fn ($s) => $s->ends_at !== null
                && in_array($s->status, [SubscriptionStatus::ACTIVE, SubscriptionStatus::TRIAL, SubscriptionStatus::EXPIRED], true))
            ->max('ends_at');
        $since = $lastEnd ? 'depuis le ' . \Carbon\Carbon::parse($lastEnd)->format('d/m/Y') : 'aucun abonnement';
        if ($this->orders_blocked) {
            $notes[] = 'commandes bloquées';
        }

        return $state('expired', implode(' · ', array_merge([$since], $notes)));
    }

    public function getPublicUrlAttribute(): string
    {
        return route('r.menu', $this->slug);
    }

    /**
     * Check if the restaurant has been verified by admin (RCCM validated)
     */
    public function getIsVerifiedAttribute(): bool
    {
        return !is_null($this->verified_at);
    }

    /**
     * Check if the restaurant has RCCM documents pending verification
     */
    public function getHasPendingVerificationAttribute(): bool
    {
        return !empty($this->rccm) && !empty($this->rccm_document_path) && is_null($this->verified_at);
    }

    // =========================================================================
    // METHODS
    // =========================================================================

    /**
     * Validate the restaurant
     */
    public function validate(): bool
    {
        $this->status = RestaurantStatus::ACTIVE;
        $this->validated_at = now();
        $this->suspended_at = null;
        $this->suspension_reason = null;
        $this->orders_blocked = false;
        
        return $this->save();
    }

    /**
     * Suspend the restaurant
     */
    public function suspend(string $reason = null): bool
    {
        $this->status = RestaurantStatus::SUSPENDED;
        $this->suspended_at = now();
        $this->suspension_reason = $reason;
        $this->orders_blocked = true;
        
        return $this->save();
    }

    /**
     * Mark as expired
     */
    public function markAsExpired(): bool
    {
        $this->status = RestaurantStatus::EXPIRED;
        $this->orders_blocked = true;
        
        return $this->save();
    }

    /**
     * Check if restaurant can create more of a resource type
     */
    public function canCreate(string $type): bool
    {
        $plan = $this->effectivePlan();

        if (!$plan) {
            return false;
        }

        $counts = [
            'dishes' => $this->dishes()->count(),
            'categories' => $this->categories()->count(),
            'employees' => $this->users()->where('role', 'employee')->count(),
        ];

        $current = $counts[$type] ?? 0;

        return !$plan->isLimitReached($type, $current);
    }

    /**
     * Get remaining quota for a resource type
     */
    public function getRemainingQuota(string $type): int
    {
        $plan = $this->effectivePlan();

        if (!$plan) {
            return 0;
        }

        $limits = [
            'dishes' => $plan->max_dishes,
            'categories' => $plan->max_categories,
            'employees' => $plan->max_employees,
        ];

        $counts = [
            'dishes' => $this->dishes()->count(),
            'categories' => $this->categories()->count(),
            'employees' => $this->users()->where('role', 'employee')->count(),
        ];

        $limit = $limits[$type] ?? 0;
        $current = $counts[$type] ?? 0;

        return max(0, $limit - $current);
    }

    /**
     * Check if restaurant has a specific feature
     */
    public function hasFeature(string $feature): bool
    {
        // Pendant l'essai : fonctions du plan Pro (voir effectivePlan())
        return $this->effectivePlan()?->hasFeature($feature) ?? false;
    }

    /**
     * Check if restaurant has the multi-spaces feature (Plan GOLD)
     */
    public function hasMultiSpaces(): bool
    {
        return $this->hasFeature('multi_spaces');
    }

    /**
     * Get decrypted Lygos API key
     */
    public function getLygosApiKey(): ?string
    {
        if (!$this->lygos_api_key) {
            return null;
        }
        try {
            return decrypt($this->lygos_api_key);
        } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
            // If decryption fails (invalid key or corrupted data), return null
            return null;
        }
    }

    /**
     * Get decrypted Lygos API secret
     */
    public function getLygosApiSecret(): ?string
    {
        if (!$this->lygos_api_secret) {
            return null;
        }
        try {
            return decrypt($this->lygos_api_secret);
        } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
            // If decryption fails (invalid key or corrupted data), return null
            return null;
        }
    }

    /**
     * Set encrypted Lygos API key
     */
    public function setLygosApiKeyAttribute($value): void
    {
        $this->attributes['lygos_api_key'] = $value ? encrypt($value) : null;
    }

    /**
     * Set encrypted Lygos API secret
     */
    public function setLygosApiSecretAttribute($value): void
    {
        $this->attributes['lygos_api_secret'] = $value ? encrypt($value) : null;
    }

    public function hasWaveBusiness(): bool
    {
        return $this->wave_business_enabled && !empty($this->wave_business_phone);
    }

    /**
     * Au moins un moyen de paiement utilisable au checkout (mêmes règles que Public\Checkout :
     * Wave, Jeko intégré ou espèces à la livraison).
     */
    public function hasCheckoutPaymentMethod(): bool
    {
        if ($this->cash_on_delivery) {
            return true;
        }

        if ($this->jekoSubMerchant && $this->jekoSubMerchant->isIntegrated()) {
            return true;
        }

        $wave = app(\App\Services\WaveGateway::class);

        return ($this->hasWaveBusiness() ? $wave->forRestaurant($this) : $wave->forPlatform())->isConfigured();
    }

    /**
     * Raison pour laquelle la commande en ligne est impossible (null si elle est possible).
     * Affichée sur /r/{slug} avec les boutons Appeler / WhatsApp ; /commander renvoie au menu.
     * Les horaires (fermé/ouvert) sont gérés à part par isOpenNow().
     */
    public function onlineOrderingUnavailableReason(): ?string
    {
        $label = $this->isShop() ? 'Cette boutique' : 'Ce commerce';

        if (!$this->can_accept_orders) {
            return "{$label} ne prend pas de commandes en ligne pour le moment.";
        }

        if (!$this->hasCheckoutPaymentMethod()) {
            return "{$label} n'a pas encore activé le paiement des commandes en ligne.";
        }

        return null;
    }

    /**
     * Numéro du commerce au format international (chiffres seuls) pour wa.me.
     * Un numéro ivoirien saisi sans indicatif (10 chiffres) reçoit 225.
     */
    public function whatsappDigits(): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $this->phone);
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 10) {
            $digits = '225' . $digits;
        }

        return strlen($digits) >= 8 ? $digits : null;
    }

    /**
     * Des horaires ont été saisis (au moins un jour ouvert avec une heure d'ouverture).
     * Sans horaires, isOpenNow() laisse commander mais on n'affiche pas « Ouvert ».
     */
    public function hasOpeningHours(): bool
    {
        foreach ((array) $this->opening_hours as $day) {
            if (is_array($day) && ($day['is_open'] ?? !($day['closed'] ?? false)) && !empty($day['open'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if restaurant is open now
     */
    public function isOpenNow(): bool
    {
        if (!$this->opening_hours) {
            return true; // Default to open if no hours set
        }

        $now = now()->setTimezone($this->timezone ?? 'Africa/Abidjan');
        $dayOfWeek = strtolower($now->format('l'));
        
        $todayHours = $this->opening_hours[$dayOfWeek] ?? null;
        
        // Check if restaurant is closed for this day
        // Support both 'is_open' => true and 'closed' => false formats
        if (!$todayHours) {
            return false;
        }
        
        $isOpenToday = $todayHours['is_open'] ?? !($todayHours['closed'] ?? false);
        if (!$isOpenToday) {
            return false;
        }

        $openTime = $todayHours['open'] ?? '00:00';
        $closeTime = $todayHours['close'] ?? '23:59';

        // Normalize time format (ensure HH:ii format)
        $openTime = $this->normalizeTime($openTime);
        $closeTime = $this->normalizeTime($closeTime);
        
        $currentTime = $now->format('H:i');

        // Handle case where close time is after midnight (e.g., 01:00)
        // If close time is less than open time, it means it closes the next day
        if ($closeTime < $openTime) {
            // Restaurant is open if current time >= open time OR current time <= close time
            return $currentTime >= $openTime || $currentTime <= $closeTime;
        }

        // Normal case: open time < close time (same day)
        return $currentTime >= $openTime && $currentTime <= $closeTime;
    }

    /**
     * Normalize time format to HH:ii
     */
    private function normalizeTime(string $time): string
    {
        // Remove any whitespace
        $time = trim($time);
        
        // If time is in format "H:i" (single digit hour), convert to "HH:ii"
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $time, $matches)) {
            $hour = str_pad($matches[1], 2, '0', STR_PAD_LEFT);
            $minute = $matches[2];
            return "{$hour}:{$minute}";
        }
        
        return $time;
    }

    /**
     * Get next opening time
     */
    public function getNextOpeningTime(): ?string
    {
        if (!$this->opening_hours) {
            return null;
        }

        $now = now()->setTimezone($this->timezone ?? 'Africa/Abidjan');
        $days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
        $currentDayIndex = array_search(strtolower($now->format('l')), $days);
        
        if ($currentDayIndex === false) {
            return null;
        }
        
        // Check next 7 days
        for ($i = 0; $i < 7; $i++) {
            $dayIndex = ($currentDayIndex + $i) % 7;
            $day = $days[$dayIndex];
            $hours = $this->opening_hours[$day] ?? null;
            
            if ($hours && ($hours['is_open'] ?? false)) {
                $openTime = $hours['open'] ?? '00:00';
                
                if ($i === 0) {
                    // Today - check if we're before opening time
                    if ($now->format('H:i') < $openTime) {
                        return 'Aujourd\'hui à ' . $openTime;
                    }
                    // If we're past opening time today, continue to next day
                    continue;
                } else {
                    // Future day
                    $futureDate = $now->copy()->addDays($i);
                    $dayName = match($day) {
                        'monday' => 'Lundi',
                        'tuesday' => 'Mardi',
                        'wednesday' => 'Mercredi',
                        'thursday' => 'Jeudi',
                        'friday' => 'Vendredi',
                        'saturday' => 'Samedi',
                        'sunday' => 'Dimanche',
                        default => $day
                    };
                    
                    if ($i === 1) {
                        return 'Demain (' . $dayName . ') à ' . $openTime;
                    } else {
                        return $dayName . ' ' . $futureDate->format('d/m') . ' à ' . $openTime;
                    }
                }
            }
        }
        
        return null;
    }
}

