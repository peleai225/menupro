<?php

namespace Tests\Feature\Api;

use App\Models\DeliveryDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Villes de l'app client : une ville n'est livrable (has_delivery) que si un livreur validé
 * et actif y est inscrit. Abidjan, sans livreur, n'est plus proposée par l'app.
 */
class AppCitiesTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_cities_with_an_active_approved_driver_have_delivery(): void
    {
        DeliveryDriver::factory()->create(['city' => 'daloa', 'verification_status' => 'approved', 'is_active' => true]);
        DeliveryDriver::factory()->create(['city' => 'Bouake', 'verification_status' => 'approved', 'is_active' => true]);
        DeliveryDriver::factory()->create(['city' => 'Abidjan', 'verification_status' => 'pending', 'is_active' => true]);
        DeliveryDriver::factory()->create(['city' => 'Man', 'verification_status' => 'approved', 'is_active' => false]);

        $cities = collect($this->getJson('/api/v1/restaurants/cities')->assertOk()->json('data'))
            ->pluck('has_delivery', 'name');

        $this->assertTrue($cities['Daloa']);
        $this->assertTrue($cities['Bouaké'], 'sans accent côté livreur');
        $this->assertFalse($cities['Abidjan'], 'livreur non validé');
        $this->assertFalse($cities['Man'], 'livreur désactivé');
        $this->assertFalse($cities['Korhogo']);
        $this->assertCount(count(config('vitrine.app_cities')), $cities);
    }
}
