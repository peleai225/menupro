<?php

namespace App\Models;

use App\Enums\JekoSubMerchantStatus;
use App\Enums\MobileMoneyOperator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

class JekoSubMerchant extends Model
{
    protected $fillable = [
        'restaurant_id',
        'status',
        'legal_name',
        'business_type',
        'mobile_money',
        'mobile_money_operator',
        'email',
        'kyc',
        'jeko_merchant_id',
        'jeko_store_id',
        'jeko_wallet_id',
        'approved_by',
        'approved_at',
        'rejected_reason',
        'integration_metadata',
    ];

    protected $hidden = ['jeko_api_key'];

    protected $casts = [
        'status' => JekoSubMerchantStatus::class,
        'mobile_money_operator' => MobileMoneyOperator::class,
        'approved_at' => 'datetime',
        'integration_metadata' => 'array',
        'kyc' => 'array',
    ];

    /**
     * Informations exigées par Jèko pour créer le compte du commerce (POST
     * service_providers/business_onboarding, KYC niveau 0). Clé => libellé affiché.
     */
    public const KYC_FIELDS = [
        'owner_first_name' => 'Prénom du propriétaire',
        'owner_last_name' => 'Nom du propriétaire',
        'owner_sex' => 'Sexe',
        'owner_birth_date' => 'Date de naissance',
        'owner_birth_place' => 'Lieu de naissance',
        'owner_nationality' => 'Nationalité',
        'owner_country_of_residence' => 'Pays de résidence',
        'owner_city' => 'Ville du propriétaire',
        'owner_municipality' => 'Commune du propriétaire',
        'owner_address' => 'Adresse du propriétaire',
        'business_category' => "Catégorie d'activité",
        'business_category_activity' => 'Activité',
        'business_address' => 'Adresse du commerce',
        'business_city' => 'Ville du commerce',
        'business_municipality' => 'Commune du commerce',
        'estimated_revenue_low' => "Chiffre d'affaires estimé (minimum)",
        'estimated_revenue_high' => "Chiffre d'affaires estimé (maximum)",
    ];

    /** @return list<string> libellés des informations manquantes pour Jèko */
    public function missingKyc(): array
    {
        $kyc = (array) $this->kyc;

        return array_values(array_filter(
            self::KYC_FIELDS,
            fn (string $label, string $key) => !isset($kyc[$key]) || $kyc[$key] === '' || $kyc[$key] === null,
            ARRAY_FILTER_USE_BOTH
        ));
    }

    public function hasCompleteKyc(): bool
    {
        return $this->missingKyc() === [];
    }

    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function isPending(): bool
    {
        return $this->status === JekoSubMerchantStatus::PENDING;
    }

    public function isApproved(): bool
    {
        return $this->status === JekoSubMerchantStatus::APPROVED;
    }

    public function isRejected(): bool
    {
        return $this->status === JekoSubMerchantStatus::REJECTED;
    }

    public function isIntegrated(): bool
    {
        return $this->status === JekoSubMerchantStatus::INTEGRATED && !empty($this->jeko_merchant_id);
    }

    public function canReceivePayments(): bool
    {
        return $this->isIntegrated();
    }

    public function getDecryptedApiKey(): ?string
    {
        if (empty($this->jeko_api_key)) {
            return null;
        }

        try {
            return Crypt::decryptString($this->jeko_api_key);
        } catch (\Exception $e) {
            Log::channel('payments')->error(
                'JekoSubMerchant: failed to decrypt jeko_api_key',
                ['id' => $this->id, 'exception' => $e->getMessage()]
            );
            return null;
        }
    }

    public function setEncryptedApiKey(string $key): void
    {
        $this->jeko_api_key = Crypt::encryptString($key);
    }
}
