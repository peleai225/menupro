<?php

namespace App\Services;

use App\Contracts\PaymentGatewayInterface;
use App\Models\JekoSubMerchant;
use App\Models\Order;
use App\Models\Parcel;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\SystemPaymentSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class JekoGateway implements PaymentGatewayInterface
{
    protected string $baseUrl;
    protected string $apiKey    = '';
    protected string $apiKeyId  = '';
    protected string $webhookSecret = '';
    protected string $storeId   = '';
    protected string $currency;
    protected int $timeout;
    protected int $payoutTimeout;

    protected bool $isMarketplaceMode = false;
    protected ?Restaurant $restaurant = null;

    public function __construct()
    {
        $this->baseUrl      = 'https://api.jeko.africa/partner_api';
        $this->currency     = config('jeko.currency', 'XOF');
        $this->timeout      = (int) config('jeko.timeout', 30);
        $this->payoutTimeout = (int) config('jeko.payout_timeout', 60);
    }

    public function forMarketplace(Restaurant $restaurant): static
    {
        $this->isMarketplaceMode = true;
        $this->restaurant = $restaurant;
        $this->loadConfig();
        return $this;
    }

    public function forPlatform(): static
    {
        $this->isMarketplaceMode = false;
        $this->restaurant = null;
        $this->loadConfig();
        return $this;
    }

    public function forMarketplacePlatform(): static
    {
        $this->isMarketplaceMode = true;
        $this->restaurant = null;
        $this->loadConfig();
        return $this;
    }

    protected function loadConfig(): void
    {
        $gateway = $this->isMarketplaceMode ? 'jeko_marketplace' : 'jeko_normal';

        // Réinitialiser : une passerelle désactivée ne doit pas garder les clés d'un appel précédent
        $this->apiKey = $this->apiKeyId = $this->webhookSecret = $this->storeId = '';

        $setting = SystemPaymentSetting::where('gateway', $gateway)
            ->where('is_active', true)
            ->first();

        if ($setting) {
            $this->apiKey       = $setting->getDecryptedApiKey() ?? '';
            $this->apiKeyId     = $setting->merchant_id ?? '';
            $this->webhookSecret = $setting->getDecryptedWebhookSecret() ?? '';
            $this->storeId      = $setting->config['store_id'] ?? '';
        }
    }

    public function isConfigured(): bool
    {
        if (empty($this->apiKey)) {
            $this->loadConfig();
        }
        return !empty($this->apiKey) && !empty($this->apiKeyId);
    }

    protected function client(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::withHeaders([
            'X-API-KEY'    => $this->apiKey,
            'X-API-KEY-ID' => $this->apiKeyId,
        ])->acceptJson();
    }

    /**
     * Crée une demande de paiement Jeko (payment_requests) avec redirection.
     * Montant en FCFA — converti en centimes pour l'API.
     */
    public function createPayment(Order|Subscription|Parcel $entity, string $successUrl, string $errorUrl, string $paymentMethod = 'wave'): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'error' => 'Jeko API key not configured'];
        }

        if ($entity instanceof Order) {
            $amountCents = (int) $entity->total * 100;
        } elseif ($entity instanceof Parcel) {
            $amountCents = (int) $entity->price * 100;
        } else {
            $amountCents = (int) ($entity->amount_paid > 0 ? $entity->amount_paid : ($entity->plan?->price ?? 0)) * 100;
        }

        $reference = match (true) {
            $entity instanceof Order => 'ORDER-' . $entity->id . '-' . time(),
            // Colis : reconnu par le webhook Jeko (JekoWebhookController::findParcel)
            $entity instanceof Parcel => 'PARCEL-' . $entity->id . '-' . time() . random_int(100, 999),
            // Suffixe aléatoire : deux tentatives dans la même seconde (double appui, relance)
            // gardent des références distinctes (un échec ancien n'annule pas la relance)
            default => 'SUB-' . $entity->id . '-' . time() . random_int(100, 999),
        };

        try {
            $payload = [
                'storeId'        => $this->storeId,
                'amountCents'    => $amountCents,
                'currency'       => $this->currency,
                'reference'      => $reference,
                'paymentDetails' => [
                    'type' => 'redirect',
                    'data' => [
                        'paymentMethod' => $paymentMethod,
                        'successUrl'    => $successUrl,
                        'errorUrl'      => $errorUrl,
                    ],
                ],
            ];

            $response = $this->client()
                ->timeout($this->timeout)
                ->post("{$this->baseUrl}/payment_requests", $payload);

            if ($response->successful()) {
                $data = $response->json();

                Log::channel('payments')->info('Jeko payment request created', [
                    'entity_type'    => self::entityType($entity),
                    'entity_id'      => $entity->id,
                    'payment_id'     => $data['id'] ?? null,
                    'amount_cents'   => $amountCents,
                    'payment_method' => $paymentMethod,
                    'success_url'    => $successUrl,
                ]);

                return [
                    'success'     => true,
                    'payment_id'  => $data['id'] ?? $reference,
                    'payment_url' => $data['redirectUrl'] ?? '',
                    'reference'   => $reference,
                    'status'      => 'pending',
                ];
            }

            Log::channel('payments')->error('Jeko payment request failed', [
                'entity_type' => self::entityType($entity),
                'entity_id'   => $entity->id,
                'status'      => $response->status(),
                'body'        => $response->json(),
            ]);

            return [
                'success' => false,
                'error'   => $response->json('message') ?? 'Erreur création lien de paiement Jeko',
            ];
        } catch (\Exception $e) {
            Log::channel('payments')->error('Jeko payment link exception', [
                'entity_type' => self::entityType($entity),
                'entity_id'   => $entity->id,
                'error'       => $e->getMessage(),
            ]);

            return ['success' => false, 'error' => 'Impossible de contacter Jeko'];
        }
    }

    private static function entityType(object $entity): string
    {
        return match (true) {
            $entity instanceof Order => 'order',
            $entity instanceof Parcel => 'parcel',
            default => 'subscription',
        };
    }

    /**
     * Récupère le statut d'une demande de paiement.
     */
    public function getPaymentStatus(string $paymentId): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'error' => 'Jeko API key not configured'];
        }

        try {
            $response = $this->client()
                ->timeout(15)
                ->get("{$this->baseUrl}/payment_links/{$paymentId}");

            if ($response->successful()) {
                $data = $response->json();
                // Pour un lien à usage unique : canReceivePayments=false = paiement complété
                $completed = isset($data['allowMultiplePayments'])
                    && $data['allowMultiplePayments'] === false
                    && ($data['canReceivePayments'] ?? true) === false;

                return [
                    'success'   => true,
                    'status'    => $completed ? 'success' : 'pending',
                    'data'      => $data,
                ];
            }

            return ['success' => false, 'error' => 'Paiement introuvable'];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Effectue un payout (virement) vers un bénéficiaire.
     * $amount en FCFA — converti en centimes pour l'API.
     */
    public function payout(string $recipient, int $amount, string $recipientName = '', string $reason = '', string $reference = '', string $paymentMethod = 'wave'): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'error' => 'Jeko API key not configured'];
        }

        if ($amount < 1) {
            return ['success' => false, 'error' => 'Montant trop faible (min 1 FCFA)'];
        }

        if (empty($reference)) {
            throw new \InvalidArgumentException('payout() reference must not be empty — it is the idempotency key');
        }

        $amountCents = $amount * 100;
        $description = $reason ?: 'Reversement commande MenuPro';

        $contact = $this->createContact($recipient, $recipientName ?: 'Restaurant MenuPro', $paymentMethod);

        if (!$contact['success']) {
            return $contact;
        }

        try {
            $response = $this->client()
                ->timeout($this->payoutTimeout)
                ->post("{$this->baseUrl}/transfers", [
                    'storeId'     => $this->storeId,
                    'contactId'   => $contact['contact_id'],
                    'amountCents' => $amountCents,
                    'currency'    => $this->currency,
                    'description' => $description,
                    'reference'   => $reference,
                ]);

            if ($response->successful()) {
                $data = $response->json();

                Log::channel('payments')->info('Jeko payout succeeded', [
                    'transfer_id' => $data['id'] ?? null,
                    'recipient'   => $recipient,
                    'amount_cents' => $amountCents,
                    'reference'   => $reference,
                ]);

                return [
                    'success'     => true,
                    'transfer_id' => $data['id'],
                    'status'      => $data['status'] ?? 'pending',
                    'data'        => $data,
                ];
            }

            $errorData = $response->json();

            Log::channel('payments')->error('Jeko payout failed', [
                'status'    => $response->status(),
                'recipient' => $recipient,
                'amount_cents' => $amountCents,
                'error'     => $errorData,
            ]);

            return [
                'success' => false,
                'error'   => $errorData['message'] ?? "Erreur Jeko payout (HTTP {$response->status()})",
                'data'    => $errorData,
            ];
        } catch (\Exception $e) {
            Log::channel('payments')->error('Jeko payout exception', [
                'recipient'   => $recipient,
                'amount_cents' => $amountCents,
                'error'       => $e->getMessage(),
            ]);

            return ['success' => false, 'error' => 'Impossible de contacter Jeko pour le payout'];
        }
    }

    /**
     * Crée un contact bénéficiaire Jeko (Mobile Money).
     */
    public function createContact(string $phone, string $name = '', string $paymentMethod = 'wave'): array
    {
        try {
            $response = $this->client()
                ->timeout($this->timeout)
                ->post("{$this->baseUrl}/contacts", [
                    'name'          => $name ?: 'Restaurant MenuPro',
                    'paymentMethod' => $paymentMethod,
                    'identifier'    => ['number' => $phone],
                ]);

            if ($response->successful()) {
                return [
                    'success'    => true,
                    'contact_id' => $response->json('id'),
                ];
            }

            // Contact déjà existant — récupérer depuis la liste
            if (in_array($response->status(), [409, 422])) {
                return $this->getExistingContact($phone);
            }

            return [
                'success' => false,
                'error'   => $response->json('message') ?? 'Contact création échouée',
            ];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    protected function getExistingContact(string $phone): array
    {
        try {
            $response = $this->client()
                ->timeout($this->timeout)
                ->get("{$this->baseUrl}/contacts");

            if ($response->successful()) {
                $contacts = $response->json() ?? [];

                foreach ($contacts as $contact) {
                    $identifier = $contact['identifier']['number'] ?? '';
                    if ($identifier === $phone) {
                        return ['success' => true, 'contact_id' => $contact['id']];
                    }
                }
            }

            return ['success' => false, 'error' => 'Contact introuvable'];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Intègre un restaurant comme sous-marchand Jeko (Service Provider API).
     */
    public function integrateSubMerchant(JekoSubMerchant $subMerchant): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'error' => 'Jeko Marketplace API key not configured'];
        }

        $restaurant = $subMerchant->restaurant;

        // Normalise le téléphone en +225XXXXXXXXXX (10 chiffres après +225)
        $digits = preg_replace('/\D/', '', $subMerchant->mobile_money);

        // Déjà avec indicatif 225 et 10 chiffres
        if (str_starts_with($digits, '225') && strlen($digits) === 13) {
            $phone = '+' . $digits;
        }
        // Indicatif 225 mais 9 chiffres → ajouter 0
        elseif (str_starts_with($digits, '225') && strlen($digits) === 12) {
            $phone = '+225' . '0' . substr($digits, 3);
        }
        // Numéro local 10 chiffres avec 0
        elseif (str_starts_with($digits, '0') && strlen($digits) === 10) {
            $phone = '+225' . $digits;
        }
        // Numéro local 9 chiffres sans 0 → ajouter 0
        elseif (strlen($digits) === 9) {
            $phone = '+225' . '0' . $digits;
        }
        // Numéro local 10 chiffres
        elseif (strlen($digits) === 10) {
            $phone = '+225' . $digits;
        }
        // Fallback
        else {
            $phone = '+225' . $digits;
        }


        // Depuis novembre 2026, Jèko exige le KYC niveau 0 complet (sinon 422) : informations
        // saisies par le commerce dans son dossier (JekoSubMerchant::KYC_FIELDS)
        if (!$subMerchant->hasCompleteKyc()) {
            return [
                'success' => false,
                'error'   => 'Dossier incomplet pour Jèko : ' . implode(', ', $subMerchant->missingKyc()),
            ];
        }
        $kyc = (array) $subMerchant->kyc;

        try {
            // Étape 1 : onboarder l'entreprise (schéma ServiceProviders_onboardBusiness)
            $onboardResponse = $this->client()
                ->timeout($this->timeout)
                ->post("{$this->baseUrl}/service_providers/business_onboarding", [
                    'owner' => [
                        'phone'              => $phone,
                        'firstName'          => $kyc['owner_first_name'],
                        'lastName'           => $kyc['owner_last_name'],
                        'sex'                => $kyc['owner_sex'],
                        'birthDate'          => $kyc['owner_birth_date'],
                        'birthPlace'         => $kyc['owner_birth_place'],
                        'nationality'        => $kyc['owner_nationality'],
                        'countryOfResidence' => $kyc['owner_country_of_residence'],
                        'city'               => $kyc['owner_city'],
                        'municipality'       => $kyc['owner_municipality'],
                        'address'            => $kyc['owner_address'],
                    ],
                    'business' => [
                        'name'                 => $subMerchant->legal_name,
                        'category'             => $kyc['business_category'],
                        'categoryActivity'     => $kyc['business_category_activity'],
                        'address'              => $kyc['business_address'],
                        'city'                 => $kyc['business_city'],
                        'municipality'         => $kyc['business_municipality'],
                        'estimatedRevenueLow'  => (int) $kyc['estimated_revenue_low'],
                        'estimatedRevenueHigh' => (int) $kyc['estimated_revenue_high'],
                    ],
                ]);

            if (!$onboardResponse->successful()) {
                if ($onboardResponse->status() === 409) {
                    // Restaurant déjà onboardé — récupérer le businessId déjà stocké en DB
                    $existingBusinessId = $subMerchant->jeko_merchant_id
                        ?? ($subMerchant->integration_metadata['business_id'] ?? null);

                    if (!$existingBusinessId) {
                        Log::channel('payments')->error('Jeko 409 but no stored businessId', [
                            'restaurant_id' => $subMerchant->restaurant_id,
                        ]);
                        return ['success' => false, 'error' => 'Ce numéro Mobile Money a déjà un compte Jèko : il faut le rattacher à MenuPro (le propriétaire valide la demande dans son application Jèko) ou utiliser un autre numéro.'];
                    }

                    // Continuer avec le businessId connu
                    $onboardData = ['business' => ['id' => $existingBusinessId]];
                } else {
                    Log::channel('payments')->error('Jeko onboarding failed', [
                        'restaurant_id' => $subMerchant->restaurant_id,
                        'status'        => $onboardResponse->status(),
                        'error'         => $onboardResponse->json(),
                    ]);
                    // 422 : Jèko liste les champs refusés (errors[].field) — on les affiche à l'admin
                    $fields = collect($onboardResponse->json('errors') ?? [])->pluck('field')->filter()->implode(', ');

                    return [
                        'success' => false,
                        'error'   => $onboardResponse->json('message')
                            ?? ($fields !== '' ? "Jèko refuse ces champs : {$fields}" : 'Onboarding Jeko échoué (HTTP ' . $onboardResponse->status() . ')'),
                    ];
                }
            } else {
                $onboardData = $onboardResponse->json();
            }

            $businessId = $onboardData['business']['id'] ?? null;

            if (!$businessId) {
                return ['success' => false, 'error' => 'Jeko onboarding: businessId manquant dans la réponse'];
            }

            // Étape 2 : créer une clé API pour ce marchand
            $keyResponse = $this->client()
                ->timeout($this->timeout)
                ->post("{$this->baseUrl}/service_providers/business_api_keys", [
                    'merchantBusinessId' => $businessId,
                    'name'               => 'MenuPro — ' . $subMerchant->legal_name,
                ]);

            if (!$keyResponse->successful()) {
                Log::channel('payments')->error('Jeko API key creation failed', [
                    'restaurant_id' => $subMerchant->restaurant_id,
                    'business_id'   => $businessId,
                    'status'        => $keyResponse->status(),
                    'error'         => $keyResponse->json(),
                ]);
                return [
                    'success' => false,
                    'error'   => $keyResponse->json('message') ?? 'Création clé API marchand échouée',
                ];
            }

            $keyData = $keyResponse->json();

            Log::channel('payments')->info('Jeko sub-merchant integrated', [
                'restaurant_id' => $subMerchant->restaurant_id,
                'business_id'   => $businessId,
                'key_id'        => $keyData['id'] ?? null,
            ]);

            return [
                'success'     => true,
                'merchant_id' => $businessId,
                'store_id'    => $onboardData['business']['id'] ?? $businessId,
                'api_key'     => $keyData['key'] ?? null,
                'api_key_id'  => $keyData['id'] ?? null,
            ];
        } catch (\Exception $e) {
            Log::channel('payments')->error('Jeko sub-merchant integration exception', [
                'restaurant_id' => $subMerchant->restaurant_id,
                'error'         => $e->getMessage(),
            ]);

            return ['success' => false, 'error' => 'Impossible de contacter Jeko'];
        }
    }

    /**
     * Catégories d'activité Jèko et leurs activités : [{id, name, activities: [{id, name}]}].
     * Mis en cache 12 h ; liste vide si Jèko ne répond pas (le formulaire passe alors en saisie libre).
     */
    public function onboardingActivities(): array
    {
        return $this->serviceProviderReference('activities', 'activities');
    }

    /** Villes Jèko et leurs communes : [{id, name, municipalities: [{id, name}]}]. Cache 12 h. */
    public function onboardingLocations(): array
    {
        return $this->serviceProviderReference('locations', 'municipalities');
    }

    private function serviceProviderReference(string $endpoint, string $childrenKey): array
    {
        $cached = \Illuminate\Support\Facades\Cache::get("jeko:sp:{$endpoint}");
        if (is_array($cached) && $cached !== []) {
            return $cached;
        }

        if (!$this->isConfigured()) {
            return [];
        }

        try {
            $response = $this->client()->timeout($this->timeout)
                ->withHeaders(['Accept-Language' => 'fr'])
                ->get("{$this->baseUrl}/service_providers/{$endpoint}");
        } catch (\Exception $e) {
            Log::channel('payments')->warning("Jeko {$endpoint} unreachable", ['error' => $e->getMessage()]);
            return [];
        }

        $items = $response->successful() ? $response->json() : null;
        if (!is_array($items)) {
            Log::channel('payments')->warning("Jeko {$endpoint} failed", ['status' => $response->status()]);
            return [];
        }

        // Ne garder que la structure documentée (id, name, enfants id/name)
        $list = collect($items)
            ->filter(fn ($item) => is_array($item) && isset($item['id'], $item['name']))
            ->map(fn ($item) => [
                'id' => (string) $item['id'],
                'name' => (string) $item['name'],
                $childrenKey => collect($item[$childrenKey] ?? [])
                    ->filter(fn ($child) => is_array($child) && isset($child['id'], $child['name']))
                    ->map(fn ($child) => ['id' => (string) $child['id'], 'name' => (string) $child['name']])
                    ->values()->all(),
            ])
            ->values()->all();

        if ($list !== []) {
            \Illuminate\Support\Facades\Cache::put("jeko:sp:{$endpoint}", $list, now()->addHours(12));
        }

        return $list;
    }

    /**
     * Vérifie la signature HMAC d'un webhook Jeko.
     * Header: Jeko-Signature (HMAC-SHA256 hex du raw body)
     */
    public function verifyWebhookSignature(string $rawPayload, string $signatureHeader): bool
    {
        // Tolère « sha256=<hex> », les majuscules et les espaces : un simple écart de format
        // rejetait le webhook (401) et l'abonnement payé restait « En attente ».
        $signature = strtolower(trim($signatureHeader));
        if (str_starts_with($signature, 'sha256=')) {
            $signature = substr($signature, 7);
        }

        if (empty($this->webhookSecret) || $signature === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $rawPayload, $this->webhookSecret);

        return hash_equals($expected, $signature);
    }

    /** Pour les journaux de diagnostic (jamais la valeur du secret). */
    public function hasWebhookSecret(): bool
    {
        return !empty($this->webhookSecret);
    }
}
