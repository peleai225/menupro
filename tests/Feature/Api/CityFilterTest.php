<?php

namespace Tests\Feature\Api;

use App\Models\Dish;
use App\Models\Restaurant;
use Tests\Feature\Plans\PricingGridTestCase;

/**
 * Filtre ville de l'API client : « Daloa » = « daloa » = « DALOA », « Bouaké » = « Bouake »,
 * « San-Pédro » = « San Pedro » (texte libre saisi par les commerçants).
 */
class CityFilterTest extends PricingGridTestCase
{
    private function shop(string $city, string $name): Restaurant
    {
        $restaurant = $this->subscribedRestaurant('essentiel', ['city' => $city, 'name' => $name, 'is_on_platform' => true]);
        Dish::factory()->create(['restaurant_id' => $restaurant->id, 'is_featured' => true]);

        return $restaurant;
    }

    public function test_normalized_city_ignores_case_accents_and_hyphens(): void
    {
        $this->assertSame('daloa', Restaurant::normalizeCity('  DALOA '));
        $this->assertSame('bouake', Restaurant::normalizeCity('Bouaké'));
        $this->assertSame('san pedro', Restaurant::normalizeCity('San-Pédro'));
    }

    public function test_city_filter_is_insensitive_to_case_accents_and_hyphens(): void
    {
        $daloaUpper = $this->shop('DALOA', 'Maquis Majuscule');
        $daloaLower = $this->shop('daloa', 'Maquis Minuscule');
        $bouake = $this->shop('Bouake', 'Maquis Bouaké');
        $sanPedro = $this->shop('San Pedro', 'Maquis San Pedro');

        foreach (['Daloa', 'daloa', 'DALOA'] as $city) {
            $ids = array_column($this->getJson('/api/v1/restaurants?city=' . urlencode($city))->assertOk()->json('data'), 'id');
            $this->assertEqualsCanonicalizing([$daloaUpper->id, $daloaLower->id], $ids, $city);
        }

        $this->assertSame([$bouake->id], array_column($this->getJson('/api/v1/restaurants?city=' . urlencode('Bouaké'))->json('data'), 'id'));
        $this->assertSame([$sanPedro->id], array_column($this->getJson('/api/v1/restaurants?city=' . urlencode('San-Pédro'))->json('data'), 'id'));
        $this->assertSame([], $this->getJson('/api/v1/restaurants?city=Korhogo')->json('data'));

        $dishCities = collect($this->getJson('/api/v1/restaurants/featured-dishes?city=daloa')->json('data'))->pluck('restaurant.id')->unique()->sort()->values()->all();
        $this->assertEqualsCanonicalizing([$daloaUpper->id, $daloaLower->id], $dishCities);
    }

    public function test_a_city_change_is_taken_into_account_immediately(): void
    {
        $restaurant = $this->shop('Daloa', 'Maquis Mobile');
        $this->getJson('/api/v1/restaurants?city=daloa')->assertJsonCount(1, 'data');

        $restaurant->update(['city' => 'Gagnoa']);

        $this->getJson('/api/v1/restaurants?city=daloa')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/restaurants?city=GAGNOA')->assertJsonCount(1, 'data');
    }
}
