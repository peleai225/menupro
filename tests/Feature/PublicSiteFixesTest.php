<?php

namespace Tests\Feature;

use App\Models\Dish;
use App\Models\Restaurant;
use App\Models\SystemSetting;
use Tests\Feature\Plans\PricingGridTestCase;

/**
 * Correctifs du site public : commande impossible expliquée, contact, WhatsApp flottant,
 * commerces montrables (sitemap / vitrine / app), Alpine PWA, GA4, alias ?plan=restaurant.
 */
class PublicSiteFixesTest extends PricingGridTestCase
{
    private function onlineRestaurant(array $attributes = [], bool $withDish = true): Restaurant
    {
        $restaurant = $this->subscribedRestaurant('essentiel', array_merge([
            'is_on_platform' => true,
            'cash_on_delivery' => true,
            'phone' => '05 01 02 03 04',
            'opening_hours' => null,
        ], $attributes));

        if ($withDish) {
            Dish::factory()->create(['restaurant_id' => $restaurant->id]);
        }

        return $restaurant;
    }

    // ── 1. Commande en ligne impossible ─────────────────────────────────────

    public function test_checkout_of_a_blocked_restaurant_redirects_with_a_message_and_contact_buttons(): void
    {
        $restaurant = $this->onlineRestaurant(['orders_blocked' => true]);

        $this->get(route('r.checkout', $restaurant->slug))
            ->assertRedirect(route('r.menu', $restaurant->slug))
            ->assertSessionHas('warning');

        $this->get(route('r.menu', $restaurant->slug))
            ->assertOk()
            ->assertSee('Commande en ligne indisponible')
            ->assertSee('tel:0501020304', false)
            ->assertSee('https://wa.me/2250501020304', false);
    }

    public function test_checkout_with_an_empty_cart_explains_the_redirect(): void
    {
        $restaurant = $this->onlineRestaurant();

        $this->assertNull($restaurant->onlineOrderingUnavailableReason());

        $this->get(route('r.checkout', $restaurant->slug))
            ->assertRedirect(route('r.menu', $restaurant->slug))
            ->assertSessionHas('warning');

        $this->get(route('r.menu', $restaurant->slug))
            ->assertOk()
            ->assertDontSee('Commande en ligne indisponible');
    }

    // ── 2. Contact ──────────────────────────────────────────────────────────

    public function test_contact_page_never_shows_the_example_address(): void
    {
        SystemSetting::set('contact_email', 'hello@example.com', 'string', 'Email de contact');

        $this->get(route('contact'))
            ->assertOk()
            ->assertSee('contact@menupro.ci')
            ->assertDontSee('hello@example.com')
            ->assertSee('name="whatsapp"', false);
    }

    public function test_contact_form_accepts_whatsapp_without_email_but_requires_one_of_them(): void
    {
        $payload = ['name' => 'Awa Koné', 'subject' => 'Démo', 'message' => str_repeat('Bonjour MenuPro ', 3), 'type' => 'demo'];

        $this->post(route('contact.send'), $payload)->assertSessionHasErrors('email');

        $this->post(route('contact.send'), $payload + ['whatsapp' => '07 00 00 00 00'])
            ->assertSessionHasNoErrors();
    }

    // ── 3. WhatsApp flottant ────────────────────────────────────────────────

    public function test_floating_whatsapp_button_is_on_public_pages_and_restaurant_pages(): void
    {
        $restaurant = $this->onlineRestaurant();

        $this->get(route('home'))->assertSee('https://wa.me/2250501862640', false);
        $this->get(route('contact'))->assertSee('https://wa.me/2250501862640', false);
        $this->get(route('r.menu', $restaurant->slug))->assertSee('https://wa.me/2250501862640', false);
    }

    // ── 4. Commerces montrables + « Ouvert » ────────────────────────────────

    public function test_restaurants_without_dishes_and_test_accounts_are_hidden_everywhere(): void
    {
        $visible = $this->onlineRestaurant(['name' => 'Maquis Visible']);
        $empty = $this->onlineRestaurant(['name' => 'Maquis Vide'], withDish: false);
        $test = $this->onlineRestaurant(['name' => 'Pele Food Test']);
        $test->forceFill(['slug' => 'pelefood'])->saveQuietly();
        $demo = $this->onlineRestaurant(['name' => 'Maquis Demo', 'is_demo' => true]);

        $ids = array_column($this->getJson('/api/v1/restaurants')->assertOk()->json('data'), 'id');
        $this->assertSame([$visible->id], $ids);

        $sitemap = $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringContainsString('/r/' . $visible->slug . '<', $sitemap);
        $this->assertStringNotContainsString('/r/' . $empty->slug . '<', $sitemap);
        $this->assertStringNotContainsString('/r/pelefood<', $sitemap);
        $this->assertStringNotContainsString('/r/' . $demo->slug . '<', $sitemap);

        $this->get(route('home'))
            ->assertSee('Maquis Visible')
            ->assertDontSee('Maquis Vide')
            ->assertDontSee('Pele Food Test')
            ->assertDontSee('Maquis Demo');
    }

    public function test_open_state_requires_opening_hours(): void
    {
        $withoutHours = $this->onlineRestaurant();
        $allDay = ['is_open' => true, 'open' => '00:00', 'close' => '23:59'];
        $withHours = $this->onlineRestaurant(['opening_hours' => array_fill_keys(
            ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'], $allDay
        )]);

        $byId = collect($this->getJson('/api/v1/restaurants')->json('data'))->keyBy('id');
        $this->assertFalse($byId[$withoutHours->id]['has_opening_hours']);
        $this->assertTrue($byId[$withoutHours->id]['is_open'], 'sans horaires, on peut toujours commander');
        $this->assertTrue($byId[$withHours->id]['has_opening_hours']);

        $open = array_column($this->getJson('/api/v1/restaurants?open_now=1')->json('data'), 'id');
        $this->assertSame([$withHours->id], $open);

        $this->get(route('r.menu', $withoutHours->slug))->assertDontSee('Ouvert maintenant');
        $this->get(route('r.menu', $withHours->slug))->assertSee('Ouvert maintenant');
    }

    // ── 5. Alpine PWA ───────────────────────────────────────────────────────

    public function test_pwa_install_component_is_defined_before_alpine_starts(): void
    {
        $restaurant = $this->onlineRestaurant();
        $html = $this->get(route('r.menu', $restaurant->slug))->assertOk()->getContent();

        $definition = strpos($html, 'window.pwaSmartInstall = function');
        $this->assertNotFalse($definition);
        $this->assertLessThan(strpos($html, '</head>'), $definition);
        $this->assertStringNotContainsString("Alpine.data('pwaSmartInstall'", $html);
    }

    // ── 7. Google Analytics 4 ───────────────────────────────────────────────

    public function test_ga4_is_loaded_immediately_on_site_and_restaurant_pages(): void
    {
        config(['support.google_analytics_id' => 'G-TEST1234']);
        $restaurant = $this->onlineRestaurant();

        foreach ([route('home'), route('r.menu', $restaurant->slug)] as $url) {
            $this->get($url)
                ->assertSee('<script async src="https://www.googletagmanager.com/gtag/js?id=G-TEST1234"></script>', false)
                ->assertDontSee("window.addEventListener('load', function() {\n            var s = document.createElement('script');", false);
        }
    }

    public function test_a_gtm_container_id_is_not_loaded_through_gtag(): void
    {
        config(['support.google_analytics_id' => '']);
        SystemSetting::set('google_analytics_id', 'GTM-PVQPNBC3', 'string', 'ID Google Analytics GA4');

        $this->get(route('home'))->assertDontSee('gtag/js?id=GTM-PVQPNBC3', false);
    }

    // ── 8. ?plan= sur /inscription ──────────────────────────────────────────

    public function test_public_plan_links_use_the_restaurant_alias(): void
    {
        $this->get(route('pricing'))->assertSee('plan=restaurant', false)->assertDontSee('plan=essentiel', false);
        $this->get(route('home'))->assertDontSee('plan=essentiel', false);

        foreach (['restaurant', 'essentiel'] as $param) {
            $this->get(route('register', ['plan' => $param]))
                ->assertOk()
                ->assertViewHas('plan', fn ($plan) => $plan->slug === 'essentiel');
        }
    }
}
