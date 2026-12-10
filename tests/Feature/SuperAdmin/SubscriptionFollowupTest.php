<?php

namespace Tests\Feature\SuperAdmin;

use App\Enums\RestaurantStatus;
use App\Enums\SubscriptionStatus;
use App\Http\Controllers\SuperAdmin\SubscriptionFollowupController;
use App\Models\Plan;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\SubscriptionFollowup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Page « Relances abonnements » : liste des commerces à appeler et journal des appels.
 */
class SubscriptionFollowupTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->superAdmin()->create(['admin_permissions' => null]);
        $this->plan = Plan::factory()->create(['name' => 'Restaurant']);
    }

    private function restaurantWith(string $name, array $subscription, array $restaurant = []): Restaurant
    {
        $r = Restaurant::factory()->create(['name' => $name, 'phone' => '0707070707'] + $restaurant);
        Subscription::factory()->create($subscription + ['restaurant_id' => $r->id, 'plan_id' => $this->plan->id]);

        return $r;
    }

    public function test_lists_expiring_pending_and_expired_but_not_healthy_ones(): void
    {
        $this->restaurantWith('Essai Bientôt Fini', [
            'status' => SubscriptionStatus::TRIAL, 'is_trial' => true, 'amount_paid' => 0, 'ends_at' => now()->addDays(2),
        ]);
        $this->restaurantWith('Paiement Coincé', [
            'status' => SubscriptionStatus::PENDING, 'amount_paid' => 15000, 'ends_at' => null, 'starts_at' => null,
        ]);
        $this->restaurantWith('Expiré Récent', [
            'status' => SubscriptionStatus::EXPIRED, 'ends_at' => now()->subDays(10),
        ]);
        $this->restaurantWith('Tout Va Bien', ['status' => SubscriptionStatus::ACTIVE, 'ends_at' => now()->addDays(25)]);
        $this->restaurantWith('Trop Ancien', ['status' => SubscriptionStatus::EXPIRED, 'ends_at' => now()->subDays(200)]);
        $this->restaurantWith('En Attente Validation', [
            'status' => SubscriptionStatus::EXPIRED, 'ends_at' => now()->subDays(5),
        ], ['status' => RestaurantStatus::PENDING]);

        $this->actingAs($this->admin)
            ->get(route('super-admin.subscriptions.followups.index'))
            ->assertOk()
            ->assertSeeInOrder(['Essai Bientôt Fini', 'Paiement Coincé', 'Expiré Récent'])
            ->assertDontSee('Tout Va Bien')
            ->assertDontSee('Trop Ancien')
            ->assertDontSee('En Attente Validation')
            ->assertSee('https://wa.me/2250707070707', false);
    }

    public function test_recording_a_call_shows_it_and_refusals_are_hidden_by_default(): void
    {
        $r = $this->restaurantWith('Chez Awa', ['status' => SubscriptionStatus::EXPIRED, 'ends_at' => now()->subDays(3)]);

        $this->actingAs($this->admin)
            ->post(route('super-admin.subscriptions.followups.store', $r), [
                'outcome' => 'promised',
                'note' => 'Paie vendredi par Wave',
                'next_contact_on' => now()->addDays(2)->toDateString(),
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('subscription_followups', [
            'restaurant_id' => $r->id, 'user_id' => $this->admin->id, 'outcome' => 'promised',
        ]);

        $this->actingAs($this->admin)
            ->get(route('super-admin.subscriptions.followups.index'))
            ->assertSee('Promet de payer')
            ->assertSee('Paie vendredi par Wave');

        SubscriptionFollowup::create(['restaurant_id' => $r->id, 'user_id' => $this->admin->id, 'outcome' => 'not_interested']);

        $this->actingAs($this->admin)
            ->get(route('super-admin.subscriptions.followups.index'))
            ->assertDontSee('Chez Awa');

        $this->actingAs($this->admin)
            ->get(route('super-admin.subscriptions.followups.index', ['refus' => 1]))
            ->assertSee('Chez Awa');
    }

    public function test_rejects_unknown_outcome_and_past_callback_date(): void
    {
        $r = $this->restaurantWith('Chez Awa', ['status' => SubscriptionStatus::EXPIRED, 'ends_at' => now()->subDays(3)]);

        $this->actingAs($this->admin)
            ->post(route('super-admin.subscriptions.followups.store', $r), [
                'outcome' => 'paid',
                'next_contact_on' => now()->subDay()->toDateString(),
            ])
            ->assertSessionHasErrors(['outcome', 'next_contact_on']);

        $this->assertDatabaseCount('subscription_followups', 0);
    }

    public function test_employee_without_subscriptions_section_is_refused(): void
    {
        $employee = User::factory()->superAdmin()->create(['admin_permissions' => ['orders']]);

        $this->actingAs($employee)
            ->get(route('super-admin.subscriptions.followups.index'))
            ->assertForbidden();
    }

    public function test_whatsapp_link_adds_ivorian_prefix(): void
    {
        $this->assertStringStartsWith('https://wa.me/2250788193186?text=', SubscriptionFollowupController::whatsappLink('07 88 19 31 86', 'x'));
        $this->assertStringStartsWith('https://wa.me/2250788193186?text=', SubscriptionFollowupController::whatsappLink('+225 07 88 19 31 86', 'x'));
        $this->assertNull(SubscriptionFollowupController::whatsappLink(null, 'x'));
    }
}
