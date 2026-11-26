<?php

namespace Tests\Feature\Parcels;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Production : un premier passage de la migration colis s'est arrêté après la création de
 * `parcels` (DDL MySQL non transactionnel) → « Table 'parcels' already exists » à chaque
 * déploiement, et toutes les migrations suivantes bloquées. Rejouée, elle doit compléter
 * ce qui manque sans erreur.
 */
class ParcelsMigrationIdempotenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_parcels_migration_completes_a_partial_run_and_can_be_replayed(): void
    {
        // État partiel : `parcels` existe, la suite de la migration n'a pas tourné
        Schema::dropIfExists('delivery_partner_webhook_logs');
        Schema::table('delivery_cities', fn ($table) => $table->dropColumn('parcel_pricing'));

        $migration = require database_path('migrations/2026_11_19_100001_create_parcels_table.php');
        $migration->up();
        $migration->up(); // rejouable

        $this->assertTrue(Schema::hasTable('delivery_partner_webhook_logs'));
        $this->assertTrue(Schema::hasColumn('delivery_cities', 'parcel_pricing'));
        $this->assertTrue(Schema::hasIndex('parcels', 'parcels_reference_unique'));
        $this->assertTrue(Schema::hasIndex('parcels', 'parcels_partner_external_unique'));
        $this->assertTrue(Schema::hasIndex('driver_earnings', 'uq_driver_earnings_parcel'));
        $this->assertTrue(Schema::hasIndex('driver_cash_debts', 'uq_driver_cash_debts_parcel'));
        $this->assertTrue(collect(Schema::getForeignKeys('parcels'))->contains(fn ($fk) => $fk['columns'] === ['driver_id']));
    }
}
