<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Journal des relances commerciales (appels, WhatsApp) des commerces dont l'essai ou
 * l'abonnement se termine ou a expiré. Une ligne par contact : on garde l'historique.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('subscription_followups')) {
            return;
        }

        Schema::create('subscription_followups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('outcome', 30);
            $table->text('note')->nullable();
            $table->date('next_contact_on')->nullable();
            $table->timestamps();

            $table->index(['restaurant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_followups');
    }
};
