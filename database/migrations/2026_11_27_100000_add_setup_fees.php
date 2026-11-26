<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offre « Digitalisation clé en main » : frais d'installation par plan, payés une seule
 * fois avec le premier abonnement (Jeko ou paiement manuel validé par l'admin).
 *  - plans.setup_fee               : montant (FCFA, 0 = pas de frais), réglé dans l'admin ;
 *  - subscriptions.setup_fee_amount : part d'installation incluse dans amount_paid ;
 *  - restaurants.setup_fee_paid_at  : installation réglée (plus jamais facturée).
 * Idempotente (hasColumn), comme la migration colis.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('plans', 'setup_fee')) {
            Schema::table('plans', function (Blueprint $table) {
                $table->unsignedInteger('setup_fee')->default(0)->after('weekly_price');
            });
        }

        if (!Schema::hasColumn('subscriptions', 'setup_fee_amount')) {
            Schema::table('subscriptions', function (Blueprint $table) {
                $table->unsignedInteger('setup_fee_amount')->default(0)->after('amount_paid');
            });
        }

        if (!Schema::hasColumn('restaurants', 'setup_fee_paid_at')) {
            Schema::table('restaurants', function (Blueprint $table) {
                $table->timestamp('setup_fee_paid_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('restaurants', fn (Blueprint $table) => $table->dropColumn('setup_fee_paid_at'));
        Schema::table('subscriptions', fn (Blueprint $table) => $table->dropColumn('setup_fee_amount'));
        Schema::table('plans', fn (Blueprint $table) => $table->dropColumn('setup_fee'));
    }
};
