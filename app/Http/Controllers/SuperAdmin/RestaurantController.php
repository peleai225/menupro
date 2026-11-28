<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Enums\RestaurantStatus;
use App\Enums\SubscriptionStatus;
use App\Exports\RestaurantsExport;
use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Plan;
use App\Models\User;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Notifications\RestaurantRejectedNotification;
use App\Notifications\RestaurantValidatedNotification;
use App\Services\PlatformMetrics;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;

class RestaurantController extends Controller
{
    /**
     * Display a listing of restaurants.
     */
    public function index(Request $request): View
    {
        // subscriptions : vrai statut (essai / payé / expiré / bloqué) via Restaurant::billingStatus()
        $query = Restaurant::with([
            'currentPlan',
            'owner',
            'subscriptions' => fn ($q) => $q->withoutGlobalScope('restaurant'),
        ]);

        // Filters
        if ($request->filled('etat') && array_key_exists($request->etat, Restaurant::BILLING_STATES)) {
            $query->billingState($request->etat);
        }

        // Ancien filtre sur restaurants.status (liens existants)
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('plan')) {
            $query->where('current_plan_id', $request->plan);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('city', 'like', "%{$search}%");
            });
        }

        // GPS filter — restaurants sur la marketplace de livraison sans coordonnées valides
        if ($request->get('gps') === 'missing') {
            $query->where('is_on_platform', true)
                  ->where(function ($q) {
                      $q->whereNull('latitude')->orWhereNull('longitude');
                  });
        }

        // Verification filter
        if ($request->filled('verification')) {
            switch ($request->verification) {
                case 'verified':
                    $query->whereNotNull('verified_at');
                    break;
                case 'pending_verification':
                    $query->whereNotNull('rccm')
                          ->whereNotNull('rccm_document_path')
                          ->whereNull('verified_at');
                    break;
                case 'no_rccm':
                    $query->where(function ($q) {
                        $q->whereNull('rccm')
                          ->orWhereNull('rccm_document_path');
                    });
                    break;
            }
        }

        $restaurants = $query->latest()->paginate(20)->withQueryString();

        $plans = Plan::active()->ordered()->get();

        // Stats — hors comptes démo (et supprimés, via SoftDeletes)
        $metrics = app(PlatformMetrics::class);
        $stats = [
            'total' => $metrics->restaurants()->count(),
            // Actifs = abonnement payant ou essai encore valide (définition unique PlatformMetrics)
            'active' => $metrics->activeRestaurantsCount(),
            // Compteur de l'onglet de filtre « status = active » (champ restaurants.status)
            'status_active' => $metrics->restaurants()->where('status', RestaurantStatus::ACTIVE)->count(),
            'pending' => $metrics->restaurants()->where('status', RestaurantStatus::PENDING)->count(),
            'suspended' => $metrics->restaurants()->where('status', RestaurantStatus::SUSPENDED)->count(),
            'expired' => $metrics->restaurants()->where('status', RestaurantStatus::EXPIRED)->count(),
            'pending_verification' => Restaurant::whereNotNull('rccm')
                ->whereNotNull('rccm_document_path')
                ->whereNull('verified_at')
                ->count(),
            // Onglets par état réel (hors démo)
            'billing' => collect(array_keys(Restaurant::BILLING_STATES))
                ->mapWithKeys(fn ($state) => [$state => $metrics->restaurants()->billingState($state)->count()])
                ->all(),
            'gps_missing' => Restaurant::where('is_on_platform', true)
                ->where(function ($q) {
                    $q->whereNull('latitude')->orWhereNull('longitude');
                })
                ->count(),
        ];

        return view('pages.super-admin.restaurants', compact('restaurants', 'plans', 'stats'));
    }

    /**
     * Display the specified restaurant.
     */
    public function show(Restaurant $restaurant): View
    {
        $restaurant->load([
            'currentPlan',
            'owner',
            'subscriptions' => fn($q) => $q->with('plan')->latest()->limit(10),
            'categories' => fn($q) => $q->withCount('dishes'),
        ]);

        // Stats
        $stats = [
            'dishes_count' => $restaurant->dishes()->count(),
            'categories_count' => $restaurant->categories()->count(),
            'orders_count' => $restaurant->orders()->count(),
            // CA : commandes payées non annulées/remboursées (même définition que PlatformMetrics)
            'total_revenue' => $restaurant->orders()->withoutGlobalScope('restaurant')->revenue()->sum('total'),
            'recent_orders' => $restaurant->orders()->latest()->limit(5)->get(),
        ];

        $plans = Plan::active()->ordered()->get();

        return view('pages.super-admin.restaurant-show', compact('restaurant', 'stats', 'plans'));
    }

    /**
     * Update the specified restaurant.
     */
    public function update(Request $request, Restaurant $restaurant): RedirectResponse
    {
        $request->validate([
            'current_plan_id'   => ['nullable', 'exists:plans,id'],
            'type'              => ['nullable', 'string', \Illuminate\Validation\Rule::in(\App\Support\BusinessType::values())],
            'platform_category' => ['nullable', 'string', 'max:50'],
        ]);

        $data = [];

        if ($request->filled('current_plan_id')) {
            $data['current_plan_id'] = $request->current_plan_id;
        }

        if ($request->filled('type')) {
            $data['type'] = $request->type;
        }

        if ($request->has('platform_category')) {
            $data['platform_category'] = $request->platform_category ?: null;
        }

        if (!empty($data)) {
            $restaurant->update($data);
            return back()->with('success', 'Restaurant mis à jour avec succès.');
        }

        return back()->with('info', 'Aucune modification effectuée.');
    }

    /**
     * Rendre visible (ou retirer) le commerce sur app.menupro.ci. Contrôles : commerce
     * actif, GPS valide, catégorie de l'app (PlatformListing).
     */
    public function togglePlatform(Request $request, Restaurant $restaurant, \App\Services\PlatformListing $listing): RedirectResponse
    {
        $data = $request->validate([
            'visible' => ['required', 'boolean'],
            'platform_category' => ['nullable', 'string', \Illuminate\Validation\Rule::in(array_keys(\App\Services\PlatformListing::CATEGORIES))],
        ]);

        if (!$request->boolean('visible')) {
            $listing->disable($restaurant);

            return back()->with('success', "{$restaurant->name} n'est plus visible sur app.menupro.ci.");
        }

        $blockers = $listing->enable($restaurant, $data['platform_category'] ?? $restaurant->platform_category);

        return $blockers
            ? back()->with('error', 'Impossible de rendre visible : ' . implode(' ', $blockers))
            : back()->with('success', "{$restaurant->name} est visible sur app.menupro.ci.");
    }

    /**
     * Approve a pending restaurant.
     */
    public function approve(Restaurant $restaurant): RedirectResponse
    {
        if ($restaurant->status !== RestaurantStatus::PENDING) {
            return back()->with('error', 'Ce restaurant n\'est pas en attente de validation.');
        }

        // Activate restaurant using the validate method
        $restaurant->validate();

        // Démarrer l'essai gelé à l'inscription (starts_at/ends_at étaient nuls).
        $trial = $restaurant->subscriptions()
            ->where('is_trial', true)
            ->whereNull('starts_at')
            ->latest()
            ->first();

        if ($trial) {
            // Démarre l'essai et clôt tout autre abonnement active/trial resté ouvert.
            // Durée = config('plans.trial_days') (30 j) : la valeur stockée à l'inscription peut
            // dater d'une ancienne règle (7 j avant le 25/10, 14 j par défaut de colonne).
            $trialDays = (int) config('plans.trial_days', 30);
            $trial->activateExclusively([
                'trial_days' => $trialDays,
                'starts_at' => now(),
                'ends_at'   => now()->addDays($trialDays),
            ]);
        }

        // Abonnement payant en attente : activé seulement si l'encaissement est confirmé (paid_at,
        // posé par le webhook / la validation d'un paiement manuel). Un abonnement en attente non
        // payé le reste : valider un commerce ne doit jamais offrir un abonnement.
        $subscription = $restaurant->subscriptions()
            ->where('status', SubscriptionStatus::PENDING)
            ->whereNotNull('paid_at')
            ->latest()
            ->first();

        if ($subscription) {
            // Devient l'unique abonnement en cours (l'essai éventuel ci-dessus est clôturé)
            $subscription->activateExclusively(['status' => SubscriptionStatus::ACTIVE]);
        }

        // Visible sur app.menupro.ci tout de suite si GPS valide et au moins un plat actif
        $listed = app(\App\Services\PlatformListing::class)->enableOnApprovalIfReady($restaurant->fresh());

        // Notify owner
        if ($restaurant->owner) {
            $restaurant->owner->notify(new RestaurantValidatedNotification($restaurant));
        }

        return back()->with('success', $listed
            ? 'Restaurant validé avec succès et visible sur app.menupro.ci.'
            : 'Restaurant validé avec succès. Pas encore visible sur app.menupro.ci (GPS ou plat manquant) : utilisez le bouton « Visible sur app.menupro.ci » quand il sera prêt.');
    }

    /**
     * Reject a pending restaurant.
     */
    public function reject(Request $request, Restaurant $restaurant): RedirectResponse
    {
        if ($restaurant->status !== RestaurantStatus::PENDING) {
            return back()->with('error', 'Ce restaurant n\'est pas en attente de validation.');
        }

        $request->validate([
            'rejection_reason' => ['required', 'string', 'max:1000'],
        ]);

        $restaurant->update([
            'status' => RestaurantStatus::SUSPENDED,
            'suspended_at' => now(),
            'suspension_reason' => 'Rejeté lors de la validation : ' . $request->rejection_reason,
        ]);

        // Notify owner
        if ($restaurant->owner) {
            $restaurant->owner->notify(new RestaurantRejectedNotification($restaurant, $request->rejection_reason));
        }

        return back()->with('success', 'Restaurant rejeté. Le propriétaire a été notifié.');
    }

    /**
     * Suspend a restaurant.
     */
    public function suspend(Request $request, Restaurant $restaurant): RedirectResponse
    {
        $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $restaurant->suspend($request->reason);

        return back()->with('success', 'Restaurant suspendu.');
    }

    /**
     * Reactivate a suspended restaurant.
     */
    public function reactivate(Restaurant $restaurant): RedirectResponse
    {
        if (!in_array($restaurant->status, [RestaurantStatus::SUSPENDED, RestaurantStatus::EXPIRED])) {
            return back()->with('error', 'Ce restaurant ne peut pas être réactivé.');
        }

        $restaurant->validate();

        return back()->with('success', 'Restaurant réactivé.');
    }

    /**
     * Extend subscription manually.
     */
    public function extendSubscription(Request $request, Restaurant $restaurant): RedirectResponse
    {
        $methods = \App\Services\LedgerService::MANUAL_PAYMENT_METHODS;

        $request->validate([
            'plan_id' => ['required', 'exists:plans,id'],
            'days' => ['required', 'integer', 'min:1', 'max:365'],
            'reason' => ['required', 'string', 'max:255'],
            // Paiement reçu hors plateforme (dépôt Jeko, espèces, Wave…) — 0 = offert (geste commercial)
            'amount_received' => ['nullable', 'integer', 'min:0', 'max:10000000'], // vide = 0 = offert
            'received_via' => ['nullable', \Illuminate\Validation\Rule::requiredIf(fn () => (int) $request->amount_received > 0), 'in:' . implode(',', array_keys($methods))],
            'payment_reference' => ['nullable', 'string', 'max:120'],
            'paid_on' => ['nullable', 'date', 'before_or_equal:today'],
        ], [
            'received_via.required' => 'Indiquez le moyen de paiement reçu (espèces, dépôt Jeko, Wave…).',
            'paid_on.before_or_equal' => 'La date de paiement ne peut pas être dans le futur.',
        ]);

        $plan = Plan::findOrFail($request->plan_id);
        $days = (int) $request->days;
        $amount = (int) ($request->amount_received ?? 0);
        $offered = $amount === 0;
        $via = $offered ? null : $request->received_via;
        $reference = trim((string) $request->payment_reference) ?: null;
        $paidAt = $offered ? null : ($request->paid_on
            ? \Carbon\Carbon::parse($request->paid_on)->setTimeFrom(now())->min(now())
            : now());

        $subscription = new Subscription([
            'restaurant_id' => $restaurant->id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::ACTIVE,
            'is_trial' => false,
            'billing_period' => 'monthly',
            'amount_paid' => $amount,
            'payment_method' => 'admin_manual',
            // Référence obligatoire pour que le journal compte l'encaissement (LedgerService::isCollectedSubscription)
            'payment_reference' => $offered ? null : ($reference ?? 'MANUEL-' . $restaurant->id . '-' . now()->format('YmdHis')),
            'payment_metadata' => [
                'reason' => $request->reason,
                'admin_id' => auth()->id(),
                'admin_name' => auth()->user()?->name,
                'offered' => $offered,
                'received_via' => $via,
                'received_via_label' => $via ? $methods[$via]['label'] : null,
                'reference' => $reference,
                'paid_on' => $paidAt?->toDateString(),
            ],
            'paid_at' => $paidAt,
        ]);
        // Prolongation : démarre à la fin de l'abonnement payé en cours (jours restants conservés)
        $subscription->fill($subscription->paidPeriodAttributes($days));
        $subscription->save();

        // Unique abonnement en cours : clôt les anciens, plan/date de fin à jour.
        $subscription->activateExclusively();

        // Décision explicite du super-admin : lève aussi une suspension/expiration
        $restaurant->update([
            'status' => RestaurantStatus::ACTIVE,
            'orders_blocked' => false,
        ]);

        ActivityLog::log('subscription_extended', auth()->user(),
            "Prolongation manuelle de {$days} jours ({$plan->name}) — " . ($offered ? 'OFFERTE' : number_format($amount, 0, ',', ' ') . ' F reçus par ' . $methods[$via]['label']),
            ['restaurant_id' => $restaurant->id, 'subscription_id' => $subscription->id, 'amount' => $amount, 'received_via' => $via, 'reference' => $reference]
        );

        $until = $subscription->ends_at->locale('fr')->isoFormat('D MMMM YYYY');

        return back()->with('success', $offered
            ? "Abonnement prolongé de {$days} jours (jusqu'au {$until}) — OFFERT : aucun encaissement enregistré, ligne « offert » ajoutée au journal."
            : "Abonnement prolongé de {$days} jours (jusqu'au {$until}) — " . number_format($amount, 0, ',', ' ') . " F reçus par {$methods[$via]['label']} enregistrés dans le journal des transactions.");
    }

    /**
     * Impersonate a restaurant's owner.
     */
    public function impersonate(Restaurant $restaurant): RedirectResponse
    {
        $owner = $restaurant->owner;

        if (!$owner) {
            return back()->with('error', 'Ce restaurant n\'a pas de propriétaire.');
        }

        // Store original admin ID in session
        session(['impersonating_from' => auth()->id()]);

        ActivityLog::log('impersonation_start', auth()->user(),
            "Super admin impersonne le restaurant {$restaurant->name}",
            ['impersonated_user_id' => $owner->id, 'restaurant_id' => $restaurant->id]
        );

        // Login as the owner
        auth()->login($owner);
        request()->session()->regenerate();

        return redirect()->route('restaurant.dashboard')
            ->with('info', "Vous êtes maintenant connecté en tant que {$owner->name}.");
    }

    /**
     * Mark a restaurant as verified (RCCM validated).
     */
    public function verify(Restaurant $restaurant): RedirectResponse
    {
        if (!$restaurant->rccm || !$restaurant->rccm_document_path) {
            return back()->with('error', 'Ce restaurant n\'a pas fourni de documents RCCM à vérifier.');
        }

        $restaurant->update([
            'verified_at' => now(),
            'verified_by' => auth()->id(),
        ]);

        return back()->with('success', 'Restaurant marqué comme vérifié. Le badge "Vérifié" sera affiché sur sa page publique.');
    }

    /**
     * Remove verification from a restaurant.
     */
    public function unverify(Restaurant $restaurant): RedirectResponse
    {
        $restaurant->update([
            'verified_at' => null,
            'verified_by' => null,
        ]);

        return back()->with('success', 'Vérification retirée.');
    }

    /**
     * Export restaurants list to Excel.
     */
    public function export(Request $request)
    {
        $filename = 'restaurants_' . now()->format('Y-m-d') . '.xlsx';

        return Excel::download(new RestaurantsExport($request), $filename);
    }

    /**
     * Toggle demo mode for a restaurant.
     */
    public function toggleDemo(Restaurant $restaurant): RedirectResponse
    {
        $restaurant->update(['is_demo' => !$restaurant->is_demo]);

        $message = $restaurant->is_demo
            ? 'Restaurant marqué comme compte démo.'
            : 'Restaurant retiré du mode démo.';

        return back()->with('success', $message);
    }

    /**
     * Delete a restaurant.
     */
    public function destroy(Restaurant $restaurant): RedirectResponse
    {
        $this->authorize('delete', $restaurant);

        $restaurant->delete();

        return redirect()->route('super-admin.restaurants.index')
            ->with('success', 'Restaurant supprimé.');
    }

    /**
     * Stop impersonating and return to super admin.
     */
    public function stopImpersonation(Request $request): RedirectResponse
    {
        $adminId = session()->pull('impersonating_from');
        if (!$adminId) {
            return redirect()->route('super-admin.dashboard')->with('error', 'Aucune impersonation active.');
        }
        $admin = User::find($adminId);
        // Sécurité : on ne revient que vers un compte super-admin
        if (!$admin || !$admin->isSuperAdmin()) {
            return redirect()->route('login')->with('error', 'Impersonation invalide.');
        }
        ActivityLog::log('impersonation_end', $admin, "Fin d'impersonation par super admin", ['restaurant_id' => auth()->user()->restaurant_id ?? null]);
        // Le scope restaurant posé pendant l'impersonation ne doit pas suivre l'admin
        session()->forget('current_restaurant_id');
        auth()->login($admin);
        $request->session()->regenerate();
        return redirect()->route('super-admin.dashboard');
    }

}

