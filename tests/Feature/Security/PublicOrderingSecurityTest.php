<?php

namespace Tests\Feature\Security;

use App\Enums\RestaurantStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\UserRole;
use App\Livewire\Public\Checkout;
use App\Livewire\Public\RestaurantMenu;
use App\Models\Dish;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\User;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Feature\Plans\PricingGridTestCase;

/**
 * Failles corrigées : prix et promo modifiables depuis le navigateur, plat d'un autre commerce
 * dans le panier, lien de suivi d'une commande obtenu en changeant le numéro dans l'adresse,
 * abonnement en attente activé sans paiement, version de PHP annoncée.
 */
class PublicOrderingSecurityTest extends PricingGridTestCase
{
    private function shop(): Restaurant
    {
        return $this->subscribedRestaurant('essentiel', ['cash_on_delivery' => true, 'opening_hours' => null]);
    }

    private function line(Dish $dish, int $unitPrice, int $quantity = 1): array
    {
        return [
            'dish_id' => $dish->id, 'name' => $dish->name, 'image' => null,
            'unit_price' => $unitPrice, 'quantity' => $quantity, 'total' => $unitPrice * $quantity,
            'options' => [], 'options_price' => 0, 'instructions' => null,
        ];
    }

    private function placeOrder(Restaurant $restaurant): Order
    {
        Livewire::test(Checkout::class, ['slug' => $restaurant->slug])
            ->set('customer_name', 'Awa')
            ->set('customer_phone', '0700000001')
            ->set('order_type', 'takeaway')
            ->set('payment_method', 'cash_on_delivery')
            ->call('placeOrder');

        return Order::withoutGlobalScopes()->latest('id')->firstOrFail();
    }

    public function test_cart_and_promo_cannot_be_changed_from_the_browser(): void
    {
        $restaurant = $this->shop();
        $dish = Dish::factory()->create(['restaurant_id' => $restaurant->id, 'price' => 5000]);
        session()->put("cart.{$restaurant->id}", ['a' => $this->line($dish, 5000)]);

        $component = Livewire::test(Checkout::class, ['slug' => $restaurant->slug]);

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $component->set('cart.a.unit_price', 1);
    }

    public function test_applied_promo_cannot_be_forged(): void
    {
        $restaurant = $this->shop();
        $dish = Dish::factory()->create(['restaurant_id' => $restaurant->id, 'price' => 5000]);
        session()->put("cart.{$restaurant->id}", ['a' => $this->line($dish, 5000)]);

        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(Checkout::class, ['slug' => $restaurant->slug])
            ->set('appliedPromo', ['id' => 1, 'code' => 'X', 'amount' => 4999, 'label' => '-99%']);
    }

    public function test_order_uses_database_prices_and_drops_foreign_dishes(): void
    {
        $restaurant = $this->shop();
        $other = $this->subscribedRestaurant('essentiel');
        $dish = Dish::factory()->create(['restaurant_id' => $restaurant->id, 'price' => 5000]);
        $foreign = Dish::factory()->create(['restaurant_id' => $other->id, 'price' => 100]);

        // Panier faussé (prix à 1 F, quantité énorme) + plat d'un autre commerce
        session()->put("cart.{$restaurant->id}", [
            'a' => $this->line($dish, 1, 5000),
            'b' => $this->line($foreign, 100),
        ]);

        $order = $this->placeOrder($restaurant);

        $this->assertSame(5000 * 99, (int) $order->subtotal);
        $this->assertSame(1, $order->items()->count());
        $this->assertSame(5000, (int) $order->items()->first()->unit_price);
    }

    public function test_promo_amount_is_recomputed_when_ordering(): void
    {
        $restaurant = $this->shop();
        $dish = Dish::factory()->create(['restaurant_id' => $restaurant->id, 'price' => 10000]);
        PromoCode::create([
            'restaurant_id' => $restaurant->id, 'code' => 'DIX', 'discount_type' => 'percentage',
            'discount_value' => 10, 'is_active' => true,
        ]);
        session()->put("cart.{$restaurant->id}", ['a' => $this->line($dish, 10000)]);

        Livewire::test(Checkout::class, ['slug' => $restaurant->slug])
            ->set('promo_code', 'DIX')
            ->call('applyPromoCode')
            ->assertSet('appliedPromo.amount', 1000)
            ->set('customer_name', 'Awa')
            ->set('customer_phone', '0700000001')
            ->set('payment_method', 'cash_on_delivery')
            ->call('placeOrder');

        $order = Order::withoutGlobalScopes()->latest('id')->firstOrFail();
        $this->assertSame(1000, (int) $order->discount_amount);
    }

    public function test_menu_refuses_a_dish_of_another_business(): void
    {
        $restaurant = $this->shop();
        Dish::factory()->create(['restaurant_id' => $restaurant->id]);
        $foreign = Dish::factory()->create(['restaurant_id' => $this->subscribedRestaurant('essentiel')->id]);

        // Introuvable (404 en production) : le plat n'appartient pas à ce commerce
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        Livewire::test(RestaurantMenu::class, ['slug' => $restaurant->slug])->call('addToCart', $foreign->id);
    }

    public function test_menu_cart_cannot_be_changed_from_the_browser(): void
    {
        $restaurant = $this->shop();
        Dish::factory()->create(['restaurant_id' => $restaurant->id]);

        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(RestaurantMenu::class, ['slug' => $restaurant->slug])->set('cart', []);
    }

    public function test_payment_return_pages_reveal_the_tracking_link_only_to_the_buyer(): void
    {
        $restaurant = $this->shop();
        $dish = Dish::factory()->create(['restaurant_id' => $restaurant->id, 'price' => 5000]);
        session()->put("cart.{$restaurant->id}", ['a' => $this->line($dish, 5000)]);
        $order = $this->placeOrder($restaurant);
        $statusUrl = route('r.order.status', [$restaurant->slug, $order->tracking_token]);

        // Le navigateur qui a commandé retrouve son suivi
        $this->get(route('r.order.cancel', [$restaurant->slug, $order]))->assertRedirect($statusUrl);

        // Un autre visiteur qui essaie des numéros ne l'obtient pas
        $this->flushSession();
        $this->get(route('r.order.cancel', [$restaurant->slug, $order]))->assertRedirect(route('r.menu', $restaurant->slug));
        $this->get(route('r.order.success', [$restaurant->slug, $order]))->assertRedirect(route('r.menu', $restaurant->slug));
        $this->get(route('r.jeko.status', [$restaurant->slug, $order->id]))->assertNotFound();

        // Numéro d'une commande d'un autre commerce
        $other = $this->subscribedRestaurant('essentiel');
        $this->get(route('r.order.cancel', [$other->slug, $order]))->assertNotFound();
    }

    public function test_approval_does_not_activate_an_unpaid_subscription(): void
    {
        $admin = User::factory()->create(['role' => UserRole::SUPER_ADMIN]);
        $unpaid = Restaurant::factory()->create(['status' => RestaurantStatus::PENDING]);
        $pending = Subscription::factory()->create([
            'restaurant_id' => $unpaid->id, 'plan_id' => $this->plan('essentiel')->id,
            'status' => SubscriptionStatus::PENDING, 'is_trial' => false, 'paid_at' => null,
            'starts_at' => null, 'ends_at' => null,
        ]);

        $this->actingAs($admin)->post(route('super-admin.restaurants.approve', $unpaid));
        $this->assertSame(SubscriptionStatus::PENDING, $pending->fresh()->status);

        $paid = Restaurant::factory()->create(['status' => RestaurantStatus::PENDING]);
        $paidSubscription = Subscription::factory()->create([
            'restaurant_id' => $paid->id, 'plan_id' => $this->plan('essentiel')->id,
            'status' => SubscriptionStatus::PENDING, 'is_trial' => false, 'paid_at' => now(),
            'starts_at' => now(), 'ends_at' => now()->addMonth(),
        ]);

        $this->actingAs($admin)->post(route('super-admin.restaurants.approve', $paid));
        $this->assertSame(SubscriptionStatus::ACTIVE, $paidSubscription->fresh()->status);
    }

    public function test_php_version_is_not_announced(): void
    {
        $this->get(route('home'))
            ->assertHeaderMissing('X-Powered-By')
            ->assertHeader('X-XSS-Protection', '0');
    }
}
