<?php

namespace Tests\Feature\Admin;

use App\Enums\RestaurantStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Dish;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\User;
use Tests\Feature\Plans\PricingGridTestCase;

/**
 * Bouton admin « Visible sur app.menupro.ci » (is_on_platform) et activation automatique à
 * la validation d'une inscription (GPS + au moins un plat).
 */
class PlatformVisibilityTest extends PricingGridTestCase
{
    private function admin(): User
    {
        return User::factory()->superAdmin()->create(['admin_permissions' => null]);
    }

    private function restaurant(array $attributes = []): Restaurant
    {
        return $this->subscribedRestaurant('essentiel', array_merge([
            'is_on_platform' => false,
            'platform_category' => null,
            'latitude' => 6.8774,
            'longitude' => -6.4502,
            'type' => 'maquis',
        ], $attributes));
    }

    public function test_admin_page_shows_the_visibility_button(): void
    {
        $restaurant = $this->restaurant();

        $this->actingAs($this->admin())->get(route('super-admin.restaurants.show', $restaurant))
            ->assertOk()
            ->assertSee('Visible sur app.menupro.ci')
            ->assertSee('Rendre visible sur app.menupro.ci')
            ->assertSee('value="maquis" selected', false); // catégorie proposée d'après le type
    }

    public function test_admin_makes_a_restaurant_visible_with_a_category_then_removes_it(): void
    {
        $restaurant = $this->restaurant();
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('super-admin.restaurants.platform', $restaurant), [
            'visible' => 1, 'platform_category' => 'poulet',
        ])->assertSessionHas('success');

        $restaurant->refresh();
        $this->assertTrue($restaurant->is_on_platform);
        $this->assertSame('poulet', $restaurant->platform_category);

        $this->actingAs($admin)->post(route('super-admin.restaurants.platform', $restaurant), ['visible' => 0])
            ->assertSessionHas('success');
        $this->assertFalse($restaurant->fresh()->is_on_platform);
    }

    public function test_visibility_is_refused_without_gps(): void
    {
        $restaurant = $this->restaurant(['latitude' => null, 'longitude' => null]);

        $this->actingAs($this->admin())->post(route('super-admin.restaurants.platform', $restaurant), [
            'visible' => 1, 'platform_category' => 'maquis',
        ])->assertSessionHas('error', fn ($message) => str_contains($message, 'Position GPS manquante'));

        $this->assertFalse($restaurant->fresh()->is_on_platform);
    }

    public function test_unknown_category_is_rejected(): void
    {
        $this->actingAs($this->admin())->post(route('super-admin.restaurants.platform', $this->restaurant()), [
            'visible' => 1, 'platform_category' => 'inexistante',
        ])->assertSessionHasErrors('platform_category');
    }

    private function pendingRegistration(array $attributes = []): Restaurant
    {
        $restaurant = Restaurant::factory()->create(array_merge([
            'status' => RestaurantStatus::PENDING,
            'is_on_platform' => false,
            'platform_category' => null,
            'latitude' => 6.8774,
            'longitude' => -6.4502,
            'type' => 'stand',
        ], $attributes));
        Subscription::withoutGlobalScopes()->create([
            'restaurant_id' => $restaurant->id, 'plan_id' => $this->plan('pro')->id,
            'status' => SubscriptionStatus::TRIAL, 'is_trial' => true, 'trial_days' => 30, 'amount_paid' => 0,
        ]);

        return $restaurant;
    }

    public function test_approval_lists_the_restaurant_automatically_when_it_has_gps_and_a_dish(): void
    {
        $restaurant = $this->pendingRegistration();
        Dish::factory()->create(['restaurant_id' => $restaurant->id]);

        $this->actingAs($this->admin())->post(route('super-admin.restaurants.approve', $restaurant))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'visible sur app.menupro.ci'));

        $restaurant->refresh();
        $this->assertTrue($restaurant->is_on_platform);
        $this->assertSame('stand', $restaurant->platform_category);
    }

    public function test_approval_does_not_list_a_restaurant_without_dish_or_gps(): void
    {
        $noDish = $this->pendingRegistration();
        $noGps = $this->pendingRegistration(['latitude' => null, 'longitude' => null]);
        Dish::factory()->create(['restaurant_id' => $noGps->id]);
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('super-admin.restaurants.approve', $noDish));
        $this->actingAs($admin)->post(route('super-admin.restaurants.approve', $noGps));

        $this->assertFalse($noDish->fresh()->is_on_platform);
        $this->assertFalse($noGps->fresh()->is_on_platform);
        $this->assertSame(RestaurantStatus::ACTIVE, $noDish->fresh()->status);
    }
}
