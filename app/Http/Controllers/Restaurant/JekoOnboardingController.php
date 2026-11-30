<?php

namespace App\Http\Controllers\Restaurant;

use App\Enums\JekoSubMerchantStatus;
use App\Enums\MobileMoneyOperator;
use App\Http\Controllers\Controller;
use App\Models\JekoSubMerchant;
use App\Models\User;
use App\Notifications\JekoOnboardingRequestNotification;
use App\Services\JekoGateway;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class JekoOnboardingController extends Controller
{
    public function show(Request $request): View
    {
        $restaurant  = $request->user()->restaurant;
        $subMerchant = $restaurant->jekoSubMerchant;
        $operators   = MobileMoneyOperator::cases();

        // Listes officielles Jèko (catégories / activités, villes / communes) pour le dossier KYC
        $jeko        = app(JekoGateway::class)->forPlatform();
        $activities  = $jeko->onboardingActivities();
        $locations   = $jeko->onboardingLocations();
        $revenueRanges = self::REVENUE_RANGES;
        $countries   = self::COUNTRIES;

        return view('restaurant.jeko-onboarding', compact(
            'restaurant', 'subMerchant', 'operators', 'activities', 'locations', 'revenueRanges', 'countries'
        ));
    }

    /** Fourchettes de chiffre d'affaires mensuel (FCFA) proposées : clé => [bas, haut, libellé]. */
    public const REVENUE_RANGES = [
        '0-500000' => [0, 500000, 'Moins de 500 000 F'],
        '500000-2000000' => [500000, 2000000, '500 000 à 2 millions F'],
        '2000000-5000000' => [2000000, 5000000, '2 à 5 millions F'],
        '5000000-10000000' => [5000000, 10000000, '5 à 10 millions F'],
        '10000000-50000000' => [10000000, 50000000, '10 à 50 millions F'],
        '50000000-200000000' => [50000000, 200000000, 'Plus de 50 millions F'],
    ];

    /** Nationalités / pays de résidence : codes ISO 3166 alpha-3 attendus par Jèko. */
    public const COUNTRIES = [
        'CIV' => 'Côte d\'Ivoire', 'BFA' => 'Burkina Faso', 'MLI' => 'Mali', 'GIN' => 'Guinée',
        'SEN' => 'Sénégal', 'NER' => 'Niger', 'TGO' => 'Togo', 'BEN' => 'Bénin', 'GHA' => 'Ghana',
        'NGA' => 'Nigeria', 'LBR' => 'Liberia', 'CMR' => 'Cameroun', 'MRT' => 'Mauritanie',
        'LBN' => 'Liban', 'FRA' => 'France', 'MAR' => 'Maroc', 'CHN' => 'Chine',
    ];

    /** Complète le dossier d'une demande existante ; si elle est déjà approuvée, relance l'intégration. */
    public function completeKyc(Request $request): RedirectResponse
    {
        $subMerchant = $request->user()->restaurant?->jekoSubMerchant;
        if (!$subMerchant || $subMerchant->isIntegrated() || $subMerchant->isRejected()) {
            return back()->with('error', 'Aucune demande Jeko à compléter.');
        }

        $validated = $request->validate($this->kycRules(), $this->kycMessages());
        $subMerchant->update(['kyc' => $this->normalizeKyc($validated['kyc'])]);

        if ($subMerchant->isApproved()) {
            try {
                \App\Jobs\IntegrateJekoSubMerchantJob::dispatchSync($subMerchant->fresh());
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::channel('payments')->error('Jeko integration after KYC failed', [
                    'sub_merchant_id' => $subMerchant->id, 'error' => $e->getMessage(),
                ]);

                return back()->with('error', 'Dossier enregistré, mais Jèko l\'a refusé : ' . $e->getMessage() . ' Corrigez les informations ou contactez MenuPro.');
            }

            return back()->with('success', 'Dossier complété : vos paiements Jeko sont activés.');
        }

        return back()->with('success', 'Dossier complété. L\'équipe MenuPro va examiner votre demande.');
    }

    /** Règles des informations KYC exigées par Jèko (JekoSubMerchant::KYC_FIELDS). */
    private function kycRules(): array
    {
        return [
            'kyc.owner_first_name' => ['required', 'string', 'max:100'],
            'kyc.owner_last_name' => ['required', 'string', 'max:100'],
            'kyc.owner_sex' => ['required', 'in:M,F'],
            'kyc.owner_birth_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:' . now()->subYears(18)->toDateString(), 'after:1900-01-01'],
            'kyc.owner_birth_place' => ['required', 'string', 'max:255'],
            'kyc.owner_nationality' => ['required', 'string', 'size:3', 'alpha'],
            'kyc.owner_country_of_residence' => ['required', 'string', 'size:3', 'alpha'],
            'kyc.owner_city' => ['required', 'string', 'max:255'],
            'kyc.owner_municipality' => ['required', 'string', 'max:255'],
            'kyc.owner_address' => ['required', 'string', 'max:255'],
            'kyc.business_category' => ['required', 'string', 'max:255'],
            'kyc.business_category_activity' => ['required', 'string', 'max:255'],
            'kyc.business_address' => ['required', 'string', 'max:255'],
            'kyc.business_city' => ['required', 'string', 'max:255'],
            'kyc.business_municipality' => ['required', 'string', 'max:255'],
            'kyc.revenue_range' => ['required', 'in:' . implode(',', array_keys(self::REVENUE_RANGES))],
        ];
    }

    private function kycMessages(): array
    {
        return [
            'kyc.owner_birth_date.before_or_equal' => 'Le propriétaire doit avoir au moins 18 ans.',
            'kyc.*.required' => 'Ce champ est obligatoire pour Jèko.',
        ];
    }

    /** Fourchette de chiffre d'affaires → montants bas / haut, codes pays en majuscules. */
    private function normalizeKyc(array $kyc): array
    {
        [$low, $high] = self::REVENUE_RANGES[$kyc['revenue_range']];
        unset($kyc['revenue_range']);
        $kyc['owner_nationality'] = strtoupper($kyc['owner_nationality']);
        $kyc['owner_country_of_residence'] = strtoupper($kyc['owner_country_of_residence']);
        $kyc['estimated_revenue_low'] = $low;
        $kyc['estimated_revenue_high'] = $high;

        return $kyc;
    }

    public function submit(Request $request): RedirectResponse
    {
        $restaurant = $request->user()->restaurant;

        // Prevent duplicate requests
        if ($restaurant->jekoSubMerchant) {
            return back()->with('error', 'Vous avez déjà soumis une demande d\'intégration Jeko.');
        }

        $validated = $request->validate(array_merge([
            'legal_name'            => ['required', 'string', 'max:255'],
            'business_type'         => ['nullable', 'string', 'max:100'],
            'mobile_money'          => ['required', 'string', 'max:20', 'regex:/^\+?[0-9]{8,15}$/'],
            'mobile_money_operator' => ['required', 'string', 'in:' . implode(',', array_column(MobileMoneyOperator::cases(), 'value'))],
            'email'                 => ['nullable', 'email', 'max:255'],
        ], $this->kycRules()), $this->kycMessages());
        $kyc = $this->normalizeKyc($validated['kyc']);

        try {
            JekoSubMerchant::create([
                'restaurant_id'         => $restaurant->id,
                'status'                => JekoSubMerchantStatus::PENDING,
                'legal_name'            => $validated['legal_name'],
                'business_type'         => $validated['business_type'] ?? 'restaurant',
                'mobile_money'          => $this->normalizePhone($validated['mobile_money']),
                'mobile_money_operator' => $validated['mobile_money_operator'],
                'email'                 => $validated['email'] ?? $restaurant->email,
                'kyc'                   => $kyc,
            ]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            return back()->with('error', 'Vous avez déjà soumis une demande d\'intégration Jeko.');
        }

        // Notify all super admins
        User::superAdmins()->get()->each(
            fn (User $admin) => $admin->notify(new JekoOnboardingRequestNotification($restaurant))
        );

        return redirect()->route('restaurant.jeko.onboarding')
            ->with('success', 'Votre demande d\'intégration Jeko a été soumise. L\'équipe MenuPro va examiner votre dossier.');
    }

    // Normalise vers +225XXXXXXXXXX requis par l'API Jeko (10 chiffres après +225)
    private function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);

        // Déjà avec indicatif 225 et 10 chiffres (format correct)
        if (str_starts_with($digits, '225') && strlen($digits) === 13) {
            return '+' . $digits;
        }

        // Indicatif 225 mais seulement 9 chiffres → ajouter 0
        if (str_starts_with($digits, '225') && strlen($digits) === 12) {
            return '+225' . '0' . substr($digits, 3);
        }

        // Numéro local avec 0 initial (10 chiffres)
        if (str_starts_with($digits, '0') && strlen($digits) === 10) {
            return '+225' . $digits;
        }

        // Numéro local sans 0 (9 chiffres) → ajouter 0
        if (strlen($digits) === 9) {
            return '+225' . '0' . $digits;
        }

        // Numéro local avec 0 déjà présent (10 chiffres)
        if (strlen($digits) === 10) {
            return '+225' . $digits;
        }

        // Fallback : ajouter +225 tel quel
        return '+225' . $digits;
    }
}
