<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Essai gratuit : 30 jours (config('plans.trial_days')). La colonne gardait le défaut
 * historique de 14 jours. Les données existantes ne sont pas touchées ici : voir
 * la commande `abonnements:prolonger-essais`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->integer('trial_days')->default(30)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->integer('trial_days')->default(14)->nullable()->change();
        });
    }
};
