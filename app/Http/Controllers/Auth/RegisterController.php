<?php

namespace App\Http\Controllers\Auth;

use App\Enums\RestaurantStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\UserRole;
use App\Enums\Crm\LeadStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Models\Crm\Lead;
use App\Models\Plan;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Crm\LeadPipelineService;
use App\Services\MoneyFusionGateway;
use App\Services\MediaUploader;
use App\Support\BusinessType;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\View\View;

class RegisterController extends Controller
{
    public function __construct(
        protected MediaUploader $mediaUploader,
        protected MoneyFusionGateway $moneyFusion,
    ) {}

    public function create(): View
    {
        $registrationsOpen = \App\Models\SystemSetting::get('registrations_open', true);
        if (!$registrationsOpen) {
            return view('pages.auth.registrations-closed');
        }

        $ref = request()->query('ref');
        if ($ref) {
            $agent = \App\Models\CommandoAgent::where('uuid', $ref)
                ->where('status_verification', 'valide')
                ->whereNull('banned_at')
                ->first();
            // Même mécanisme ref_agent pour les représentants de ville (lien de parrainage)
            $representative = $agent ? null : $this->activeRepresentativeByUuid($ref);
            if ($agent || $representative) {
                session(['register_ref_agent' => $ref]);
                cookie()->queue(cookie('ref_agent', $ref, 60 * 24 * 7)); // 7 jours
            }
        }

        // Campagne QR « inscription restaurant » : utm_campaign = code de la campagne
        // (complète la session posée par /q/{code}, ex. lien ouvert dans un autre navigateur).
        if (request()->query('utm_source') === 'qr' && ($code = request()->query('utm_campaign'))) {
            $campaign = \App\Models\QrCampaign::where('code', strtolower((string) $code))
                ->where('target_type', \App\Models\QrCampaign::TARGET_RESTAURANT_SIGNUP)
                ->first();
            if ($campaign) {
                session([\App\Models\QrCampaign::SESSION_KEY => $campaign->id]);
            }
        }

        // Token lead CRM : pré-associer un lead à cette inscription
        $leadToken = request()->query('lead');
        if ($leadToken) {
            $crmLead = Lead::where('registration_token', $leadToken)->first();
            if ($crmLead) {
                session(['crm_lead_token' => $leadToken]);
            }
        }

        // ?type=stand → force le plan Stand, pas de choix de plan à l'étape 3
        $accountType = request()->query('type');
        $isStand = $accountType === 'stand';

        if ($isStand) {
            $planSlug = 'stand';
        } else {
            $planSlug = \App\Support\VitrineGrid::resolvePlanSlug(request()->query('plan', 'essentiel'));
        }

        $plan = Plan::where('slug', $planSlug)->where('is_active', true)->first();

        if (!$plan) {
            $plan = Plan::where('is_featured', true)->where('is_active', true)->first()
                ?? Plan::where('is_active', true)->orderBy('sort_order')->first();
        }

        // Pour les stands : pas d'autres plans proposés (étape 3 simplifiée)
        $availablePlans = $isStand
            ? collect([$plan])
            : Plan::where('is_active', true)->where('slug', '!=', 'stand')->orderBy('sort_order')->get();

        // Types de commerce (config/business_types.php) groupés pour le formulaire :
        // ['restaurant' => [valeur => libellé], 'stand' => [...], 'shop' => ['boutique' => 'Boutique']].
        // ?type=boutique (ou tout type connu) → présélection ; une boutique choisit librement son plan.
        $businessTypes = [
            'restaurant' => BusinessType::optionsForGroup('restaurant'),
            'stand' => BusinessType::optionsForGroup('stand'),
            'shop' => BusinessType::optionsForGroup('shop'),
        ];
        $preselectedType = in_array($accountType, BusinessType::values(), true) ? $accountType : null;

        // Plans de l'étape 3 pour chaque offre (restaurant | stand | boutique) : l'étape 3 suit
        // l'offre choisie à l'étape 1 (Alpine), sans rechargement. Prix lus en base.
        $offerPlans = $this->offerPlans(\App\Support\VitrineGrid::resolvePlanSlug(request()->query('plan')));

        return view('pages.auth.register', compact('plan', 'availablePlans', 'isStand', 'businessTypes', 'preselectedType', 'offerPlans'));
    }

    /**
     * Plans proposés par offre (config('plans.offer_plans')), avec nom, fonctions et pack
     * adaptés au type de commerce.
     *
     * @return array<string, array{default: string, plans: array<int, array<string, mixed>>}>
     */
    protected function offerPlans(?string $requestedPlan = null): array
    {
        $active = Plan::where('is_active', true)->orderBy('sort_order')->get()->keyBy('slug');
        $result = [];

        foreach (config('plans.offer_plans', []) as $offer => $rules) {
            $slugs = $rules['plans'] ?? $active->keys()->diff($rules['exclude'] ?? [])->values()->all();
            $businessType = config("vitrine.offers.{$offer}.restaurant_type") ?: 'restaurant';

            $plans = collect($slugs)
                ->filter(fn ($slug) => $active->has($slug))
                ->map(function ($slug) use ($active, $rules, $businessType, $offer) {
                    $p = $active[$slug];

                    return [
                        'slug' => $slug,
                        'name' => $rules['names'][$slug] ?? $p->name,
                        'price' => (int) $p->price,
                        // Offre clé en main : frais d'installation (une fois, au 1er paiement)
                        'setup_fee' => (int) ($p->setup_fee ?? 0),
                        'weekly_price' => $p->supportsWeeklyBilling() && $offer === 'stand' ? (int) $p->weekly_price : 0,
                        'on_quote' => (bool) $p->is_on_quote,
                        'commission' => \App\Support\VitrineGrid::commission($slug),
                        'features' => $p->featuresFor($businessType),
                        'pack' => $rules['packs'][$slug] ?? $slug,
                        'max_dishes' => $p->max_dishes,
                        'max_employees' => $p->max_employees,
                    ];
                })
                ->values()
                ->all();

            if (!$plans) {
                continue;
            }

            $slugsAvailable = array_column($plans, 'slug');
            $default = in_array($requestedPlan, $slugsAvailable, true)
                ? $requestedPlan
                : (in_array($rules['default'] ?? null, $slugsAvailable, true) ? $rules['default'] : $slugsAvailable[0]);

            $result[$offer] = ['default' => $default, 'plans' => $plans];
        }

        return $result;
    }

    public function store(RegisterRequest $request): RedirectResponse
    {
        if (!\App\Models\SystemSetting::get('registrations_open', true)) {
            return redirect()->route('register')->with('error', 'Les inscriptions sont temporairement fermées.');
        }

        $planSlug = \App\Support\VitrineGrid::resolvePlanSlug($request->input('plan', $request->query('plan', 'essentiel')));
        $plan = Plan::where('slug', $planSlug)->where('is_active', true)->first();
        if (!$plan) {
            $plan = Plan::where('is_featured', true)->where('is_active', true)->first()
                ?? Plan::where('is_active', true)->orderBy('sort_order')->first();
        }

        // Période choisie pour APRÈS l'essai (rien n'est payé à l'inscription).
        // L'hebdomadaire n'existe que pour les plans qui l'autorisent (Stand).
        $billingPeriod = $request->billing_period ?? 'monthly';
        if ($billingPeriod === 'weekly' && !$plan->supportsWeeklyBilling()) {
            return back()->withInput()->withErrors([
                'billing_period' => "Le paiement à la semaine n'est disponible que pour le plan Stand.",
            ]);
        }

        try {
            DB::beginTransaction();

            $trialDays = (int) config('plans.trial_days', 30); // fonctions Pro pendant l'essai
            $trialEndsAt = now()->addDays($trialDays);

            $referredByAgentId = null;
            $referredByUserId = null;
            $refAgentUuid = session('register_ref_agent') ?? $request->cookie('ref_agent');
            if ($refAgentUuid) {
                $refAgent = \App\Models\CommandoAgent::where('uuid', $refAgentUuid)->valide()->first();
                if ($refAgent && !$refAgent->isBanni()) {
                    $referredByAgentId = $refAgent->id;
                } elseif ($representative = $this->activeRepresentativeByUuid($refAgentUuid)) {
                    // Lien de parrainage d'un représentant de ville → attribution par l'utilisateur
                    $referredByUserId = $representative->user_id;
                }
                session()->forget('register_ref_agent');
            }

            // Campagne QR d'origine (inscriptions issues d'une bâche / affiche)
            $qrCampaignId = session(\App\Models\QrCampaign::SESSION_KEY);
            if ($qrCampaignId && !\App\Models\QrCampaign::whereKey($qrCampaignId)->exists()) {
                $qrCampaignId = null;
            }

            // Email auto-généré si non fourni (connexion par téléphone)
            $email = $request->email ?: Str::slug($request->restaurant_name) . '.' . preg_replace('/\D/', '', $request->phone) . '@restaurant.menupro.ci';

            $restaurant = Restaurant::create([
                'name' => $request->restaurant_name,
                'type' => $request->restaurant_type ?? 'restaurant',
                'company_name' => $request->company_name,
                'rccm' => $request->rccm,
                'referred_by_agent_id' => $referredByAgentId,
                'referred_by_user_id' => $referredByUserId,
                'qr_campaign_id' => $qrCampaignId,
                'email' => $email,
                'phone' => $request->phone,
                'description' => $request->restaurant_description,
                'address' => $request->restaurant_address,
                'city' => $request->restaurant_city,
                'status' => RestaurantStatus::PENDING,
                'current_plan_id' => $plan->id,
                'subscription_ends_at' => null,
                'orders_blocked' => false,
            ]);

            if ($request->hasFile('logo')) {
                $restaurant->logo_path = $this->mediaUploader->uploadLogo(
                    $request->file('logo'),
                    $restaurant->id
                );
            }

            if ($request->hasFile('banner')) {
                $restaurant->banner_path = $this->mediaUploader->uploadBanner(
                    $request->file('banner'),
                    $restaurant->id
                );
            }

            if ($request->hasFile('rccm_document')) {
                // Justificatif privé (App\Support\PrivateDocuments) — plus dans le dossier public
                $restaurant->rccm_document_path = \App\Support\PrivateDocuments::store(
                    $request->file('rccm_document'),
                    "restaurants/{$restaurant->id}/documents/rccm"
                    // extension déduite du type réel du fichier (store()), jamais du nom envoyé
                );
            }

            $restaurant->save();

            // role et restaurant_id sont dans $guarded — assign après create()
            $user = User::create([
                'name' => $request->name,
                'email' => $email,
                'phone' => $request->phone,
                'password' => Hash::make($request->password),
                'email_verified_at' => now(),
            ]);
            $user->role = UserRole::RESTAURANT_ADMIN;
            $user->restaurant_id = $restaurant->id;
            $user->save();

            $subscription = Subscription::create([
                'restaurant_id' => $restaurant->id,
                'plan_id' => $plan->id,
                'status' => SubscriptionStatus::TRIAL,
                'is_trial' => true,
                'trial_days' => $trialDays,
                // Essai gelé : le compteur démarre à l'approbation admin (RestaurantController::approve)
                'starts_at' => null,
                'ends_at' => null,
                'amount_paid' => 0,
                'billing_period' => $billingPeriod,
                'discount_percentage' => 0,
            ]);

            DB::commit();

            // Lier au lead CRM si un token est en session
            $this->linkLeadToRestaurant($restaurant);
            session()->forget(\App\Models\QrCampaign::SESSION_KEY);

            event(new Registered($user));

            auth()->login($user);

            // L'essai démarre à l'approbation admin : pas de notification « essai démarré » ici.
            // L'approbation envoie RestaurantValidatedNotification.

            // Meta Pixel : CompleteRegistration une seule fois, sur la page affichée après l'inscription
            \App\Support\MetaPixel::flash('CompleteRegistration', [
                'content_name' => config("business_types.types.{$restaurant->type}.label", $restaurant->type),
                'content_category' => $restaurant->type,
                'status' => 'pending',
            ]);

            return redirect()->route('restaurant.pending')
                ->with('success', "Inscription reçue ! Votre restaurant est en attente de validation. Vous serez notifié dès son activation.");

        } catch (\Exception $e) {
            DB::rollBack();

            \Log::error('Registration error: ' . $e->getMessage(), [
                'exception' => $e,
                'request' => $request->except(['password']),
            ]);

            return back()
                ->withInput()
                ->with('error', 'Une erreur est survenue lors de l\'inscription. Veuillez réessayer.');
        }
    }

    public function paymentSuccess(Subscription $subscription): RedirectResponse
    {
        $user = auth()->user();
        if (!$user || !$user->belongsToRestaurant($subscription->restaurant_id)) {
            abort(403, 'Accès non autorisé à cet abonnement.');
        }

        // Idempotence : déjà actif (double clic, rafraîchissement) — rien à refaire.
        if ($subscription->status === SubscriptionStatus::ACTIVE) {
            return redirect()->route('restaurant.dashboard')
                ->with('success', 'Votre abonnement est déjà actif.');
        }

        $ref = $subscription->payment_reference;
        $gateway = $subscription->payment_metadata['gateway'] ?? 'jeko';

        // Aucune référence de paiement = aucune session de paiement n'a jamais été
        // créée pour cet abonnement (ex. essai gratuit gelé en attente de validation
        // admin). Ne jamais activer dans ce cas : ce callback ne doit confirmer qu'un
        // paiement réellement initié, jamais servir de raccourci d'activation.
        if (!$ref) {
            return redirect()->route('restaurant.pending')
                ->with('error', 'Aucun paiement à confirmer pour cet abonnement.');
        }

        // Jeko : seul le webhook (signé, serveur-à-serveur) a le droit d'activer.
        // Si on arrive ici, le webhook n'est pas encore passé (ou a échoué) — ne
        // jamais activer depuis la simple redirection navigateur de l'acheteur.
        if ($gateway === 'jeko') {
            return redirect()->route('restaurant.dashboard')
                ->with('warning', 'Paiement en cours de confirmation. Votre abonnement sera activé automatiquement dès réception.');
        }

        $paid = false;
        if ($this->moneyFusion->isConfigured()) {
            $result = $this->moneyFusion->verifyPayment($ref);
            $paid = $result['success'] && ($result['paid'] ?? false);
        }

        if (!$paid) {
            return redirect()->route('restaurant.dashboard')
                ->with('error', 'Le paiement n\'a pas été confirmé. Veuillez réessayer depuis votre tableau de bord.');
        }

        try {
            DB::beginTransaction();

            $subscription->update([
                'status' => SubscriptionStatus::ACTIVE,
                'payment_method' => $gateway,
            ]);

            $restaurant = $subscription->restaurant;
            $restaurant->update([
                'status' => RestaurantStatus::ACTIVE,
                'current_plan_id' => $subscription->plan_id,
                'subscription_ends_at' => $subscription->ends_at,
                'orders_blocked' => false,
            ]);

            DB::commit();

            try {
                app(\App\Services\CommandoCommissionService::class)
                    ->creditAgentForRestaurantSubscription($subscription->restaurant, $subscription);
            } catch (\Throwable $e) {
                \Log::error('Commission error on register payment success', [
                    'subscription_id' => $subscription->id,
                    'error' => $e->getMessage(),
                ]);
            }

            return redirect()->route('restaurant.dashboard')
                ->with('success', 'Félicitations ! Votre abonnement a été activé avec succès !');

        } catch (\Exception $e) {
            DB::rollBack();

            \Log::error('Subscription activation error: ' . $e->getMessage(), [
                'exception' => $e,
                'subscription_id' => $subscription->id,
            ]);

            return redirect()->route('restaurant.dashboard')
                ->with('error', 'Une erreur est survenue lors de l\'activation. Veuillez contacter le support.');
        }
    }

    /**
     * Représentant de ville dont le lien de parrainage porte cet uuid, si son compte est actif.
     */
    protected function activeRepresentativeByUuid(?string $uuid): ?\App\Models\Crm\RepresentativeProfile
    {
        if (!$uuid) {
            return null;
        }

        $profile = \App\Models\Crm\RepresentativeProfile::with('user')->where('uuid', $uuid)->first();
        $user = $profile?->user;

        if (!$user || $user->role !== UserRole::REPRESENTATIVE || !$user->is_active) {
            return null;
        }
        if ($user->agent_status && !$user->agent_status->canWork()) {
            return null;
        }

        return $profile;
    }

    protected function linkLeadToRestaurant(Restaurant $restaurant): void
    {
        $token = session('crm_lead_token');
        if (!$token) return;

        $lead = Lead::where('registration_token', $token)
            ->whereNull('restaurant_id')
            ->first();

        if (!$lead) return;

        $lead->update([
            'restaurant_id'   => $restaurant->id,
            'referred_by_user_id' => null, // déjà stocké sur restaurant
        ]);

        // Lier l'agent CRM comme référent du restaurant
        if ($lead->assigned_to) {
            $restaurant->update(['referred_by_user_id' => $lead->assigned_to]);
        }

        // Avancer le lead → SIGNATURE automatiquement
        if ($lead->status->canTransitionTo(LeadStatus::SIGNATURE)) {
            app(LeadPipelineService::class)->changeStatus($lead, LeadStatus::SIGNATURE);
        }

        session()->forget('crm_lead_token');
    }

    public function paymentCancel(Subscription $subscription): RedirectResponse
    {
        $user = auth()->user();
        if (!$user || !$user->belongsToRestaurant($subscription->restaurant_id)) {
            abort(403, 'Accès non autorisé à cet abonnement.');
        }

        return redirect()->route('restaurant.dashboard')
            ->with('info', 'Le paiement a été annulé. Votre compte est créé mais en attente de paiement. Vous pouvez compléter votre abonnement depuis votre tableau de bord.');
    }
}
