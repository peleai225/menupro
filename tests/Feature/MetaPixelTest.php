<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Dish;
use App\Models\Restaurant;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Plans\PricingGridTestCase;

/**
 * Meta Pixel : réglé dans le back-office (ID, activation, pages des commerces, événements),
 * META_PIXEL_ID en secours, chargé seulement avec le consentement cookies, jamais sur les
 * back-offices. Lead / CompleteRegistration envoyés une seule fois, après succès réel.
 */
class MetaPixelTest extends PricingGridTestCase
{
    private const PIXEL = '1801041844498829';

    private function withPixel(array $settings = []): void
    {
        SystemSetting::set('facebook_pixel_id', self::PIXEL, 'string');
        foreach ($settings as $key => [$value, $type]) {
            SystemSetting::set($key, $value, $type);
        }
    }

    private function storefront(): Restaurant
    {
        $restaurant = $this->subscribedRestaurant('essentiel', ['is_on_platform' => true, 'cash_on_delivery' => true]);
        Dish::factory()->create(['restaurant_id' => $restaurant->id]);

        return $restaurant;
    }

    public function test_nothing_is_loaded_without_a_pixel_id(): void
    {
        config(['support.meta_pixel_id' => '']);

        $this->get(route('home'))->assertOk()->assertDontSee('fbevents.js', false);
    }

    public function test_back_office_pixel_is_loaded_on_public_pages_with_page_view_and_consent_gate(): void
    {
        $this->withPixel();

        foreach ([route('home'), route('pricing'), route('contact'), route('register')] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('fbevents.js', false)
                ->assertSee(self::PIXEL, false)
                ->assertSee('"event":"PageView"', false)
                ->assertSee('menupro_cookie_consent', false)
                ->assertSee('menupro:cookie-consent', false)
                // Pas d'image <noscript> : elle partirait sans consentement
                ->assertDontSee('facebook.com/tr?id=', false);
        }

        // Un seul chargement (l'ancien bloc « Facebook Pixel (deferred) » est remplacé)
        $this->assertSame(1, substr_count($this->get(route('home'))->getContent(), 'fbevents.js'));
    }

    public function test_env_value_is_only_a_fallback(): void
    {
        config(['support.meta_pixel_id' => '1111111111111111']);
        $this->get(route('home'))->assertSee('1111111111111111', false);

        $this->withPixel();
        $this->get(route('home'))->assertSee(self::PIXEL, false)->assertDontSee('1111111111111111', false);
    }

    public function test_invalid_id_or_disabled_switch_loads_nothing(): void
    {
        SystemSetting::set('facebook_pixel_id', 'GTM-PVQPNBC3', 'string');
        $this->get(route('home'))->assertDontSee('fbevents.js', false);

        $this->withPixel(['meta_pixel_enabled' => [false, 'boolean']]);
        $this->get(route('home'))->assertDontSee('fbevents.js', false);
    }

    public function test_view_content_only_on_pricing(): void
    {
        $this->withPixel();

        $this->get(route('pricing'))->assertSee('"event":"ViewContent"', false);
        $this->get(route('home'))->assertDontSee('"event":"ViewContent"', false);
    }

    public function test_unchecked_events_are_not_sent(): void
    {
        $this->withPixel(['meta_pixel_events' => [['ViewContent'], 'json']]);

        $this->get(route('pricing'))
            ->assertSee('"event":"ViewContent"', false)
            ->assertDontSee('"event":"PageView"', false);
    }

    public function test_lead_is_sent_once_after_a_successful_contact_form(): void
    {
        Mail::fake();
        $this->withPixel();

        $this->get(route('contact'))->assertDontSee('"event":"Lead"', false);

        $this->from(route('contact'))->followingRedirects()->post(route('contact.send'), [
            'name' => 'Awa Koné', 'whatsapp' => '07 00 00 00 00', 'subject' => 'Démo',
            'message' => str_repeat('Bonjour MenuPro ', 3), 'type' => 'demo',
        ])->assertSee('"event":"Lead"', false);

        $this->get(route('contact'))->assertDontSee('"event":"Lead"', false);
    }

    public function test_invalid_contact_form_sends_no_lead(): void
    {
        $this->withPixel();

        $this->from(route('contact'))->followingRedirects()
            ->post(route('contact.send'), ['name' => 'Awa'])
            ->assertDontSee('"event":"Lead"', false);
    }

    public function test_complete_registration_is_sent_once_after_the_last_step(): void
    {
        $this->withPixel();

        // Le formulaire d'inscription lui-même n'envoie rien
        $this->get(route('register'))->assertDontSee('"event":"CompleteRegistration"', false);

        $html = $this->followingRedirects()->post(route('register.post'), [
            'name' => 'Awa', 'restaurant_name' => 'Maquis Awa', 'restaurant_type' => 'maquis',
            'phone' => '0700000092', 'password' => 'password123', 'plan' => 'essentiel', 'terms' => '1',
        ])->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, '"event":"CompleteRegistration"'));
        $this->assertStringContainsString('"content_name":"Maquis"', $html);
        $this->assertMatchesRegularExpression('/"event_id":"[0-9a-f-]{36}"/', $html);
        $this->assertStringContainsString('eventID', $html);

        $this->get(route('restaurant.pending'))->assertDontSee('"event":"CompleteRegistration"', false);
    }

    public function test_storefront_pages_follow_their_own_switch_and_show_the_cookie_banner(): void
    {
        $restaurant = $this->storefront();
        $this->withPixel();

        $this->get(route('r.menu', $restaurant->slug))
            ->assertSee('fbevents.js', false)
            ->assertSee('Essentiels seulement');

        SystemSetting::set('meta_pixel_storefronts', false, 'boolean');
        $this->get(route('r.menu', $restaurant->slug))
            ->assertDontSee('fbevents.js', false)
            ->assertDontSee('Essentiels seulement');
    }

    public function test_back_offices_never_load_the_pixel(): void
    {
        $this->withPixel();
        $admin = User::factory()->create(['role' => UserRole::SUPER_ADMIN]);

        $this->actingAs($admin)->get(route('super-admin.settings'))
            ->assertOk()
            ->assertDontSee('fbevents.js', false)
            ->assertSee('meta_pixel_events[]', false);
    }

    public function test_settings_are_saved_from_the_back_office(): void
    {
        $admin = User::factory()->create(['role' => UserRole::SUPER_ADMIN]);

        $this->actingAs($admin)->post(route('super-admin.settings.update'), [
            '_tab' => 'marketing',
            'facebook_pixel_id' => ' ' . self::PIXEL . ' ',
            'meta_pixel_enabled' => '1',
            'meta_pixel_storefronts' => '0',
            'meta_pixel_events' => ['', 'Lead', 'CompleteRegistration', 'Purchase'],
        ])->assertSessionHasNoErrors();

        $this->assertSame(self::PIXEL, SystemSetting::get('facebook_pixel_id'));
        $this->assertTrue(SystemSetting::get('meta_pixel_enabled'));
        $this->assertFalse(SystemSetting::get('meta_pixel_storefronts'));
        $this->assertSame(['Lead', 'CompleteRegistration'], SystemSetting::get('meta_pixel_events'));

        $this->actingAs($admin)->post(route('super-admin.settings.update'), [
            '_tab' => 'marketing', 'facebook_pixel_id' => 'abc',
        ])->assertSessionHasErrors('facebook_pixel_id');
    }
}
