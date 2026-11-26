<?php

namespace Tests\Feature\Subscription;

use App\Enums\RestaurantStatus;
use App\Enums\SubscriptionStatus;
use App\Jobs\SendSubscriptionReminders;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\SystemPaymentSetting;
use App\Models\User;
use App\Notifications\Admin\ManualPaymentDeclaredNotification;
use App\Services\SubscriptionReminderWhatsApp;
use App\Services\WhatsAppService;
use App\Support\Days;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Plans\PricingGridTestCase;

/**
 * Audit abonnements (superadmin prod) :
 *  1. essai gratuit de 30 jours partout ;
 *  2. paiements bloqués « En attente » : webhook Jeko robuste + traces, paiement manuel
 *     Wave / Orange Money validé par l'admin, rappel WhatsApp avant expiration ;
 *  3. vrai statut (essai / payé / expiré / bloqué) dans l'admin ;
 *  4. jours restants entiers et positifs.
 */
class BillingAuditFixesTest extends PricingGridTestCase
{
    private const SECRET = 'whsec-test-jeko';

    private string $paymentsLog;

    protected function setUp(): void
    {
        parent::setUp();

        $setting = new SystemPaymentSetting([
            'gateway' => 'jeko_marketplace',
            'is_active' => true,
            'mode' => 'production',
            'merchant_id' => 'key-id-test',
            'config' => ['store_id' => 'store-test'],
        ]);
        $setting->setEncryptedApiKey('api-key-test');
        $setting->setEncryptedWebhookSecret(self::SECRET);
        $setting->save();

        $this->paymentsLog = storage_path('logs/test-billing-audit-' . getmypid() . '.log');
        @unlink($this->paymentsLog);
        config(['logging.channels.payments' => ['driver' => 'single', 'path' => $this->paymentsLog]]);
    }

    protected function tearDown(): void
    {
        @unlink($this->paymentsLog);
        parent::tearDown();
    }

    // ─── Aides ──────────────────────────────────────────────────────────────

    private function superAdmin(): User
    {
        return User::factory()->superAdmin()->create(['admin_permissions' => null]);
    }

    /** Commerce dont l'essai/abonnement est fini mais resté restaurants.status = active. */
    private function expiredButActive(array $attributes = []): Restaurant
    {
        return $this->subscribedRestaurant('stand', array_merge([
            'name' => 'Top Panini',
            'status' => RestaurantStatus::ACTIVE,
            'orders_blocked' => true,
            'subscription_ends_at' => now()->subDays(26),
        ], $attributes), [
            'status' => SubscriptionStatus::EXPIRED,
            'starts_at' => now()->subDays(56),
            'ends_at' => now()->subDays(26),
        ]);
    }

    private function pendingPayment(Restaurant $restaurant, int $amount = 5000, array $metadata = []): Subscription
    {
        return Subscription::withoutGlobalScopes()->create([
            'restaurant_id' => $restaurant->id,
            'plan_id' => $this->plan('stand')->id,
            'status' => SubscriptionStatus::PENDING,
            'starts_at' => now(),
            'ends_at' => now()->addDays(30),
            'amount_paid' => $amount,
            'billing_period' => 'monthly',
            'payment_reference' => 'pr_' . $restaurant->id,
            'payment_metadata' => array_merge([
                'jeko_reference' => 'SUB-REF-' . $restaurant->id,
                'return_token' => str_repeat('t', 40),
                'initiated_at' => now()->toIso8601String(),
            ], $metadata),
        ]);
    }

    private function webhook(array $payload, ?string $signature = null): \Illuminate\Testing\TestResponse
    {
        $raw = json_encode($payload);

        return $this->call('POST', '/webhooks/jeko', [], [], [], [
            'HTTP_JEKO_SIGNATURE' => $signature ?? hash_hmac('sha256', $raw, self::SECRET),
            'CONTENT_TYPE' => 'application/json',
        ], $raw);
    }

    private function paymentPayload(string $reference, string $status = 'success', array $extra = []): array
    {
        return ['event' => 'transaction.completed', 'data' => array_merge([
            'id' => 'tx_' . $reference,
            'status' => $status,
            'transactionType' => 'payment',
            'transactionDetails' => ['reference' => $reference],
        ], $extra)];
    }

    private function enableManualPayment(): void
    {
        config(['support.manual_payment' => ['wave' => '+225 07 00 00 00 01', 'orange_money' => '', 'holder' => 'MenuPro']]);
    }

    // ── 1. Essai de 30 jours ────────────────────────────────────────────────

    public function test_trial_duration_is_30_days_on_the_site(): void
    {
        $this->assertSame(30, (int) config('plans.trial_days'));
        $this->get(route('register'))->assertOk()->assertSee('30 jours');
    }

    public function test_approval_starts_a_30_day_trial_even_when_registered_under_the_old_7_day_rule(): void
    {
        $restaurant = Restaurant::factory()->create(['status' => RestaurantStatus::PENDING]);
        $trial = Subscription::withoutGlobalScopes()->create([
            'restaurant_id' => $restaurant->id,
            'plan_id' => $this->plan('pro')->id,
            'status' => SubscriptionStatus::TRIAL,
            'is_trial' => true,
            'trial_days' => 7,
            'amount_paid' => 0,
        ]);

        $this->actingAs($this->superAdmin())->post(route('super-admin.restaurants.approve', $restaurant));

        $trial->refresh();
        $this->assertSame(30, $trial->trial_days);
        $this->assertSame(30, Days::left($trial->ends_at));
    }

    public function test_extend_trials_command_brings_running_and_too_early_expired_trials_to_30_days(): void
    {
        $running = $this->subscribedRestaurant('pro', ['subscription_ends_at' => now()->addDays(5)], [
            'status' => SubscriptionStatus::TRIAL, 'is_trial' => true, 'trial_days' => 7, 'amount_paid' => 0,
            'starts_at' => now()->subDays(2), 'ends_at' => now()->addDays(5),
        ]);
        $cutShort = $this->subscribedRestaurant('pro', ['orders_blocked' => true, 'subscription_ends_at' => now()->subDays(3)], [
            'status' => SubscriptionStatus::EXPIRED, 'is_trial' => true, 'trial_days' => 7, 'amount_paid' => 0,
            'starts_at' => now()->subDays(10), 'ends_at' => now()->subDays(3),
        ]);
        $longGone = $this->subscribedRestaurant('pro', [], [
            'status' => SubscriptionStatus::EXPIRED, 'is_trial' => true, 'trial_days' => 7, 'amount_paid' => 0,
            'starts_at' => now()->subDays(97), 'ends_at' => now()->subDays(90),
        ]);

        $this->artisan('abonnements:prolonger-essais', ['--dry-run' => true, '--inclure-expires' => true])->assertSuccessful();
        $this->assertSame(5, Days::left($running->subscriptions()->first()->ends_at), 'dry-run ne modifie rien');

        $this->artisan('abonnements:prolonger-essais', ['--inclure-expires' => true])->assertSuccessful();

        $this->assertSame(28, Days::left($running->subscriptions()->first()->ends_at));
        $this->assertSame(28, Days::left($running->fresh()->subscription_ends_at));

        $reopened = $cutShort->subscriptions()->first();
        $this->assertSame(SubscriptionStatus::TRIAL, $reopened->status);
        $this->assertSame(20, Days::left($reopened->ends_at));
        $this->assertFalse($cutShort->fresh()->orders_blocked);

        $this->assertSame(SubscriptionStatus::EXPIRED, $longGone->subscriptions()->first()->status);
    }

    // ── 2. Paiements bloqués : webhook Jeko ─────────────────────────────────

    public function test_webhook_accepts_prefixed_uppercase_signature_and_completed_status(): void
    {
        $subscription = $this->pendingPayment($this->expiredButActive());
        $payload = $this->paymentPayload('SUB-REF-' . $subscription->restaurant_id, 'COMPLETED');
        $signature = 'sha256=' . strtoupper(hash_hmac('sha256', json_encode($payload), self::SECRET));

        $this->webhook($payload, $signature)->assertOk();

        $subscription->refresh();
        $this->assertSame(SubscriptionStatus::ACTIVE, $subscription->status);
        $this->assertNotNull($subscription->paid_at);
        $this->assertNotNull($subscription->payment_metadata['webhook_received_at'] ?? null);
        $this->assertFalse($subscription->restaurant->fresh()->orders_blocked);
    }

    public function test_webhook_finds_the_subscription_by_jeko_payment_request_id(): void
    {
        $subscription = $this->pendingPayment($this->expiredButActive());

        // Référence inconnue mais identifiant de lien = payment_reference stocké à l'initiation
        $this->webhook($this->paymentPayload('autre-ref', 'success', [
            'transactionDetails' => ['reference' => 'autre-ref', 'paymentLinkId' => $subscription->payment_reference],
        ]))->assertOk();

        $this->assertSame(SubscriptionStatus::ACTIVE, $subscription->fresh()->status);
    }

    public function test_unknown_status_is_ignored_instead_of_cancelling_the_payment(): void
    {
        $subscription = $this->pendingPayment($this->expiredButActive());

        $this->webhook($this->paymentPayload('SUB-REF-' . $subscription->restaurant_id, 'processing'))
            ->assertOk()->assertJson(['status' => 'ignored']);

        $this->assertSame(SubscriptionStatus::PENDING, $subscription->fresh()->status);
    }

    public function test_rejected_or_unmatched_webhooks_are_logged_with_a_diagnosis(): void
    {
        $this->webhook($this->paymentPayload('SUB-REF-404'), 'mauvaise-signature')->assertStatus(401);
        $this->webhook($this->paymentPayload('REF-INCONNUE'))->assertOk();

        $log = (string) @file_get_contents($this->paymentsLog);
        $this->assertStringContainsString('Jeko webhook: invalid signature', $log);
        $this->assertStringContainsString('"secret_configured":true', $log);
        $this->assertStringContainsString('"reference":"SUB-REF-404"', $log);
        $this->assertStringContainsString('sans commande, colis ni abonnement correspondant', $log);
        $this->assertStringNotContainsString(self::SECRET, $log);
    }

    public function test_successful_return_without_webhook_is_recorded_for_the_admin(): void
    {
        $subscription = $this->pendingPayment($this->expiredButActive());

        $this->get("/abonnement/paiement/{$subscription->id}/" . str_repeat('t', 40) . '/succes')->assertOk();

        $this->assertSame('succes', $subscription->fresh()->payment_metadata['return_issue']);

        $this->artisan('abonnements:paiements-en-attente')
            ->expectsOutputToContain("Jeko n'a pas notifié")
            ->assertSuccessful();
    }

    // ── 2. Paiement manuel Wave / Orange Money ──────────────────────────────

    public function test_merchant_declares_a_manual_transfer_and_admins_are_notified(): void
    {
        Notification::fake();
        $this->enableManualPayment();
        $restaurant = $this->expiredButActive();
        $subscription = $this->pendingPayment($restaurant);
        $admin = $this->superAdmin();

        $owner = $this->adminOf($restaurant);
        $this->actingAs($owner)->get(route('restaurant.subscription'))
            ->assertOk()->assertSee('Payez par transfert Wave ou Orange Money')->assertSee('MP-' . $subscription->id);

        $this->actingAs($owner)->post(route('restaurant.subscription.manual', $subscription), [
            'manual_operator' => 'wave',
            'payer_phone' => '07 11 22 33 44',
            'transaction_ref' => 'WAVE-ABC-123',
        ])->assertRedirect(route('restaurant.subscription'))->assertSessionHas('success');

        $subscription->refresh();
        $this->assertSame(SubscriptionStatus::PENDING, $subscription->status);
        $this->assertSame('declared', $subscription->payment_metadata['manual']['status']);
        Notification::assertSentTo($admin, ManualPaymentDeclaredNotification::class);

        // Opérateur non configuré refusé
        $this->actingAs($owner)->post(route('restaurant.subscription.manual', $subscription), [
            'manual_operator' => 'orange_money', 'payer_phone' => '0711223344', 'transaction_ref' => 'OM-1234',
        ])->assertSessionHasErrors('manual_operator');
    }

    public function test_admin_validates_a_manual_payment_which_activates_the_subscription(): void
    {
        $this->enableManualPayment();
        $restaurant = $this->expiredButActive();
        $subscription = $this->pendingPayment($restaurant, 5000, ['manual' => [
            'operator' => 'wave', 'payer_phone' => '0711223344', 'transaction_ref' => 'WAVE-ABC-123', 'status' => 'declared',
        ]]);
        $admin = $this->superAdmin();

        $this->actingAs($admin)->get(route('super-admin.subscriptions.show', $subscription))
            ->assertOk()->assertSee('Transfert déclaré par le commerçant')->assertSee('Valider le paiement et activer');

        $this->actingAs($admin)->post(route('super-admin.subscriptions.validate-payment', $subscription))
            ->assertSessionHas('success');

        $subscription->refresh();
        $this->assertSame(SubscriptionStatus::ACTIVE, $subscription->status);
        $this->assertSame('WAVE-ABC-123', $subscription->payment_reference);
        $this->assertSame('manual_wave', $subscription->payment_method);
        $this->assertSame('validated', $subscription->payment_metadata['manual']['status']);
        $this->assertSame($admin->id, $subscription->payment_metadata['manual']['validated_by']);
        $this->assertSame(30, Days::left($subscription->ends_at));
        $this->assertFalse($restaurant->fresh()->orders_blocked);
        $this->assertSame('paid', $restaurant->fresh()->billingStatus()['key']);
    }

    public function test_admin_can_reject_a_declaration_and_the_payment_stays_pending(): void
    {
        $this->enableManualPayment();
        $subscription = $this->pendingPayment($this->expiredButActive(), 5000, ['manual' => [
            'operator' => 'wave', 'payer_phone' => '0711223344', 'transaction_ref' => 'FAUX', 'status' => 'declared',
        ]]);

        $this->actingAs($this->superAdmin())
            ->post(route('super-admin.subscriptions.reject-payment', $subscription), ['reason' => 'Transfert introuvable'])
            ->assertSessionHas('success');

        $subscription->refresh();
        $this->assertSame(SubscriptionStatus::PENDING, $subscription->status);
        $this->assertSame('rejected', $subscription->payment_metadata['manual']['status']);
    }

    public function test_choosing_manual_payment_at_checkout_never_calls_jeko(): void
    {
        Http::fake();
        $this->enableManualPayment();
        $restaurant = $this->expiredButActive();

        $this->actingAs($this->adminOf($restaurant))->post(route('restaurant.subscription.change'), [
            'plan' => 'stand', 'billing_period' => 'monthly', 'payment_gateway' => 'manual',
        ])->assertRedirect(route('restaurant.subscription') . '#paiement-manuel');

        Http::assertNothingSent();
        $this->assertSame(1, Subscription::withoutGlobalScopes()->where('restaurant_id', $restaurant->id)
            ->where('status', SubscriptionStatus::PENDING)->count());
    }

    public function test_manual_payment_is_hidden_and_refused_when_no_number_is_configured(): void
    {
        config(['support.manual_payment' => ['wave' => '', 'orange_money' => '', 'holder' => 'MenuPro']]);
        $restaurant = $this->expiredButActive();

        $this->actingAs($this->adminOf($restaurant))->post(route('restaurant.subscription.change'), [
            'plan' => 'stand', 'billing_period' => 'monthly', 'payment_gateway' => 'manual',
        ])->assertSessionHasErrors('payment_gateway');

        $this->pendingPayment($restaurant);
        $this->actingAs($this->adminOf($restaurant))->get(route('restaurant.subscription'))
            ->assertOk()->assertDontSee('Payez par transfert Wave ou Orange Money');
    }

    // ── 2. Rappel WhatsApp ──────────────────────────────────────────────────

    public function test_subscription_reminder_is_also_sent_on_whatsapp(): void
    {
        Notification::fake();
        $this->enableManualPayment();
        $restaurant = $this->subscribedRestaurant('essentiel', ['phone' => '0501020304'], [
            'ends_at' => now()->addDays(5), 'reminder_sent_at' => null, 'billing_period' => 'monthly',
        ]);
        $this->adminOf($restaurant);

        $whatsApp = $this->mock(WhatsAppService::class);
        $whatsApp->shouldReceive('send')->once()->withArgs(function (string $phone, string $message) {
            return $phone === '0501020304'
                && str_contains($message, 'dans *5 jours*')
                && str_contains($message, route('restaurant.subscription'))
                && str_contains($message, 'Wave +225 07 00 00 00 01');
        })->andReturnTrue();

        (new SendSubscriptionReminders(7))->handle();

        $this->assertNotNull($restaurant->subscriptions()->first()->reminder_sent_at);
    }

    public function test_whatsapp_reminder_wording_for_trial_ending_tomorrow(): void
    {
        $restaurant = $this->subscribedRestaurant('pro', ['name' => 'Maquis Prunel'], [
            'status' => SubscriptionStatus::TRIAL, 'is_trial' => true, 'amount_paid' => 0, 'ends_at' => now()->addDay(),
        ]);

        $message = app(SubscriptionReminderWhatsApp::class)->message($restaurant->subscriptions()->first(), 1);

        $this->assertStringContainsString('Maquis Prunel', $message);
        $this->assertStringContainsString('Votre essai gratuit MenuPro se termine *demain*', $message);
    }

    // ── 3. Vrai statut dans l'admin ─────────────────────────────────────────

    public function test_billing_status_reflects_trial_paid_expired_blocked_and_pending(): void
    {
        $expired = $this->expiredButActive();
        $trial = $this->subscribedRestaurant('pro', [], ['status' => SubscriptionStatus::TRIAL, 'is_trial' => true, 'amount_paid' => 0]);
        $paid = $this->subscribedRestaurant('essentiel');
        $suspended = $this->subscribedRestaurant('essentiel', ['status' => RestaurantStatus::SUSPENDED]);
        $pending = Restaurant::factory()->create(['status' => RestaurantStatus::PENDING]);
        $this->pendingPayment($expired);

        $this->assertSame('expired', $expired->billingStatus()['key']);
        $this->assertStringContainsString('depuis le ' . now()->subDays(26)->format('d/m/Y'), $expired->billingStatus()['detail']);
        $this->assertStringContainsString('paiement en attente : 5 000 F', $expired->billingStatus()['detail']);
        $this->assertSame('trial', $trial->billingStatus()['key']);
        $this->assertSame('paid', $paid->billingStatus()['key']);
        $this->assertSame('blocked', $suspended->billingStatus()['key']);
        $this->assertSame('pending', $pending->billingStatus()['key']);

        // Le filtre SQL suit la même définition
        foreach (['expired' => $expired, 'trial' => $trial, 'paid' => $paid, 'blocked' => $suspended, 'pending' => $pending] as $state => $restaurant) {
            $this->assertSame([$restaurant->id], Restaurant::billingState($state)->pluck('id')->all(), $state);
        }
    }

    public function test_admin_list_no_longer_shows_expired_restaurants_as_active(): void
    {
        $this->expiredButActive();
        $this->subscribedRestaurant('essentiel', ['name' => 'Maquis Payé']);
        $admin = $this->superAdmin();

        $this->actingAs($admin)->get(route('super-admin.restaurants.index'))
            ->assertOk()
            ->assertSeeInOrder(['Top Panini', 'Expiré'])
            ->assertDontSee('>Actif<', false);

        $this->actingAs($admin)->get(route('super-admin.restaurants.index', ['etat' => 'expired']))
            ->assertOk()->assertSee('Top Panini')->assertDontSee('Maquis Payé');
    }

    // ── 4. Jours restants ───────────────────────────────────────────────────

    public function test_days_left_are_whole_and_never_negative(): void
    {
        // Cas réel : Prunel, fin le 24/12, vu le 26/11 en fin de journée (affichait -28.0222…)
        $this->travelTo(now()->setDate(2026, 11, 26)->setTime(23, 32));
        $this->assertSame(28, Days::left(now()->setDate(2026, 12, 24)->setTime(0, 0)));
        $this->assertSame(28, Days::left(now()->setDate(2026, 12, 24)->setTime(23, 59)));
        $this->assertSame(0, Days::left(now()->subDays(3)));
        $this->assertSame(0, Days::left(null));

        $restaurant = $this->subscribedRestaurant('essentiel', ['name' => 'Prunel', 'subscription_ends_at' => now()->addDays(28)], [
            'ends_at' => now()->addDays(28),
        ]);
        $this->assertSame(28, $restaurant->days_until_expiration);
        $this->assertSame(28, $restaurant->subscriptions()->first()->days_remaining);

        $this->actingAs($this->superAdmin())->get(route('super-admin.subscriptions.index'))
            ->assertOk()
            ->assertSee('28 jours restants')
            ->assertDontSee('-28');
    }
}
