<?php

namespace Tests\Feature\Api;

use App\Enums\RestaurantStatus;
use App\Models\Category;
use App\Models\Dish;
use App\Models\Restaurant;
use Tests\Feature\Parcels\ParcelTestCase;

/**
 * Commande minimum (app client) : le montant est en FCFA ; le message le divisait par 100
 * (« Commande minimum : 20 FCFA » pour un minimum de 2 000 F).
 */
class MinimumOrderMessageTest extends ParcelTestCase
{
    public function test_minimum_order_message_shows_the_real_amount_in_fcfa(): void
    {
        $restaurant = Restaurant::factory()->create([
            'status' => RestaurantStatus::ACTIVE,
            'is_on_platform' => true,
            'cash_on_delivery' => true,
            'city' => 'Daloa',
            'latitude' => self::LAT,
            'longitude' => self::LNG,
            'min_order_amount' => 2000,
        ]);
        $category = Category::create(['restaurant_id' => $restaurant->id, 'name' => 'Plats', 'slug' => 'plats', 'is_active' => true]);
        $dish = Dish::factory()->create(['restaurant_id' => $restaurant->id, 'category_id' => $category->id, 'price' => 1000]);
        [$user] = $this->customer();

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/client/orders', [
            'restaurant_id' => $restaurant->id,
            'items' => [['dish_id' => $dish->id, 'quantity' => 1]],
            'delivery_lat' => $this->northKm(1),
            'delivery_lng' => self::LNG,
            'delivery_address' => 'Quartier Lobia',
            'delivery_city' => 'Daloa',
            'payment_method' => 'cash_on_delivery',
        ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Commande minimum : 2 000 FCFA');
    }
}
