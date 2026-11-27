<?php

namespace Tests\Feature\Subscription;

use App\Enums\SubscriptionStatus;
use App\Jobs\ProcessTrialExpiration;
use Tests\Feature\Plans\PricingGridTestCase;

/** Fin d'essai : commandes ouvertes 3 jours avec bandeau, puis suspendues. */
class OrderGracePeriodTest extends PricingGridTestCase
{
    public function test_orders_stay_open_during_grace_then_are_blocked(): void
    {
        $restaurant = $this->subscribedRestaurant('essentiel', ['subscription_ends_at' => now()->subDay()], [
            'status' => SubscriptionStatus::TRIAL, 'is_trial' => true, 'amount_paid' => 0, 'ends_at' => now()->subDay(),
        ]);

        (new ProcessTrialExpiration)->handle();
        $restaurant->refresh();
        $this->assertFalse($restaurant->orders_blocked);
        $this->assertTrue($restaurant->isInOrderGracePeriod());
        $this->actingAs($this->adminOf($restaurant))->get(route('restaurant.subscription'))
            ->assertOk()->assertSee('Abonnement à renouveler');

        $this->travel(3)->days();
        (new ProcessTrialExpiration)->handle();
        $this->assertTrue($restaurant->fresh()->orders_blocked);
    }
}
