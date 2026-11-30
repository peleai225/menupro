<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Informations exigées par Jèko pour créer le compte d'un commerce (KYC niveau 0, depuis
 * novembre 2026 : date et lieu de naissance, nationalité, adresses, activité, chiffre
 * d'affaires…). Voir JekoSubMerchant::KYC_FIELDS.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('jeko_sub_merchants', 'kyc')) {
            Schema::table('jeko_sub_merchants', function (Blueprint $table) {
                $table->json('kyc')->nullable()->after('email');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('jeko_sub_merchants', 'kyc')) {
            Schema::table('jeko_sub_merchants', function (Blueprint $table) {
                $table->dropColumn('kyc');
            });
        }
    }
};
