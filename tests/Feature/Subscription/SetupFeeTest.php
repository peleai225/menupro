<?php

namespace Tests\Feature\Subscription;

use App\Enums\RestaurantStatus;
use App\Enums\SubscriptionStatus;
use App\Models\LedgerEntry;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\SystemPaymentSetting;
use App\Models\User;
use App\Services\PlatformMetrics;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Plans\PricingGridTestCase;

/**
 * Offre « Digitalisation clé en main » : frais d'installation par plan (admin), affichés
 * sur /tarifs et à l'inscription, payés une seule fois avec le 1er abonnement (Jeko ou
 * paiement manuel validé), écriture « installation » au journal, hors MRR.
 */
class SetupFeeTest extends PricingGridTestCase
{
    private const SECRET = 'whsec-test-jeko';

    protected function setUp(): void
    {
        parent::setUp();
        $this->plan('essentiel')->update(['setup_fee' => 50000]);
        config(['support.manual_payment' => ['wave' => '+225 07 00 00 00 01', 'orange_money' => '', 'holder' => 'MenuPro']]);
    }

    private function superAdmin(): User
    {
        return User::factory()->superAdmin()->create(['admin_permissions' => null]);
    }

    /** Commerce en essai, jamais payé. */
    private function trialRestaurant(): Restaurant
    {
        return $this->subscribedRestaurant('essentiel', ['subscription_ends_at' => now()->addDays(10)], [
            'status' => SubscriptionStatus::TRIAL, 'is_trial' => true, 'amount_paid' => 0, 'ends_at' => now()->addDays(10),
        ]);
    }

    private function pending(Restaurant $restaurant): Subscription
    {
        return Subscription::withoutGlobalScopes()->where('restaurant_id', $restaurant->id)
            ->where('status', SubscriptionStatus::PENDING)->latest('id')->firstOrFail();
    }

    public function test_admin_sets_the_setup_fee_of_a_plan(): void
    {
        $plan = $this->plan('pro');

        $this->actingAs($this->superAdmin())->put(route('super-admin.plans.update', $plan), [
            'name' => $plan->name, 'price' => $plan->price, 'duration_days' => 30,
            'max_employees' => 10, 'setup_fee' => 75000, 'is_active' => 1,
        ])->assertSessionHasNoErrors();

        $this->assertSame(75000, $plan->fresh()->setup_fee);
    }

    public function test_setup_fee_is_shown_on_pricing_registration_and_faq(): void
    {
        $this->get(route('pricing'))->assertOk()->assertSee('+ 50 000 F d\'installation clé en main', false);
        $this->get(route('register', ['plan' => 'restaurant']))->assertOk()->assertSee('+ 50 000 F d\'installation', false);
        $this->get(route('faq'))->assertOk()
            ->assertDontSee('frais de mise en service')
            ->assertSee('Digitalisation clé en main');
    }

    public function test_first_payment_includes_the_setup_fee_once_and_admin_validation_records_it_apart(): void
    {
        $restaurant = $this->trialRestaurant();
        $owner = $this->adminOf($restaurant);

        $this->actingAs($owner)->get(route('restaurant.subscription'))
            ->assertOk()->assertSee('+ 50 000 F d\'installation clé en main', false);

        $this->actingAs($owner)->post(route('restaurant.subscription.convertTrial'), [
            'plan' => 'essentiel', 'billing_period' => 'monthly', 'payment_gateway' => 'manual',
        ]);
        $subscription = $this->pending($restaurant);
        $this->assertSame(65000, $subscription->amount_paid);
        $this->assertSame(50000, $subscription->setup_fee_amount);

        $this->actingAs($this->superAdmin())->post(route('super-admin.subscriptions.validate-payment', $subscription), [
            'transaction_ref' => 'WAVE-INSTALL-1',
        ])->assertSessionHas('success');

        $restaurant->refresh();
        $this->assertNotNull($restaurant->setup_fee_paid_at);
        $this->assertSame(0, $restaurant->setupFeeDueFor($this->plan('essentiel')), 'jamais facturé deux fois');

        $sub = LedgerEntry::where('idempotency_key', "subscription:{$subscription->id}:payment")->firstOrFail();
        $install = LedgerEntry::where('idempotency_key', "subscription:{$subscription->id}:installation")->firstOrFail();
        $this->assertSame(LedgerEntry::TYPE_SUBSCRIPTION_RESTAURANT, $sub->type);
        $this->assertSame(15000, (int) $sub->gross_amount);
        $this->assertSame(LedgerEntry::TYPE_INSTALLATION, $install->type);
        $this->assertSame(50000, (int) $install->gross_amount);

        $metrics = app(PlatformMetrics::class);
        $this->assertSame(15000, $metrics->mrr());
        $this->assertSame(15000, $metrics->subscriptionRevenue());
        $this->assertSame(50000, $metrics->installationRevenue());

        // Renouvellement : plus de frais d'installation
        $this->actingAs($owner)->post(route('restaurant.subscription.change'), [
            'plan' => 'essentiel', 'billing_period' => 'quarterly', 'payment_gateway' => 'manual',
        ]);
        $this->assertSame(0, $this->pending($restaurant)->setup_fee_amount);
    }

    public function test_setup_fee_paid_through_jeko_webhook(): void
    {
        $setting = new SystemPaymentSetting([
            'gateway' => 'jeko_marketplace', 'is_active' => true, 'mode' => 'production',
            'merchant_id' => 'key-id-test', 'config' => ['store_id' => 'store-test'],
        ]);
        $setting->setEncryptedApiKey('api-key-test');
        $setting->setEncryptedWebhookSecret(self::SECRET);
        $setting->save();
        Http::fake(['api.jeko.africa/partner_api/payment_requests' => Http::response(['id' => 'pr_1', 'redirectUrl' => 'https://pay.jeko.africa/pr_1'], 201)]);

        $restaurant = $this->trialRestaurant();
        $this->actingAs($this->adminOf($restaurant))->post(route('restaurant.subscription.convertTrial'), [
            'plan' => 'essentiel', 'billing_period' => 'monthly', 'payment_gateway' => 'jeko', 'jeko_operator' => 'wave',
        ])->assertRedirect('https://pay.jeko.africa/pr_1');

        $subscription = $this->pending($restaurant);
        Http::assertSent(fn ($request) => ($request['amountCents'] ?? null) === 6500000);

        $raw = json_encode(['event' => 'transaction.completed', 'data' => [
            'id' => 'tx_1', 'status' => 'success', 'transactionType' => 'payment',
            'transactionDetails' => ['reference' => $subscription->payment_metadata['jeko_reference']],
        ]]);
        $this->call('POST', '/webhooks/jeko', [], [], [], [
            'HTTP_JEKO_SIGNATURE' => hash_hmac('sha256', $raw, self::SECRET), 'CONTENT_TYPE' => 'application/json',
        ], $raw)->assertOk();

        $this->assertSame(SubscriptionStatus::ACTIVE, $subscription->fresh()->status);
        $this->assertNotNull($restaurant->fresh()->setup_fee_paid_at);
        $this->assertTrue(LedgerEntry::where('idempotency_key', "subscription:{$subscription->id}:installation")->exists());
    }

    public function test_existing_paying_customers_are_never_charged_the_setup_fee(): void
    {
        $paying = $this->subscribedRestaurant('essentiel', [], ['payment_reference' => 'tx_old', 'paid_at' => now()->subMonth()]);

        $this->assertSame(0, $paying->setupFeeDueFor($this->plan('essentiel')));
        $this->assertSame(0, $this->trialRestaurant()->setupFeeDueFor($this->plan('pro')), 'plan sans frais');
    }
}
