<?php

namespace Tests\Feature\Jeko;

use App\Enums\JekoSubMerchantStatus;
use App\Enums\UserRole;
use App\Models\JekoSubMerchant;
use App\Models\SystemPaymentSetting;
use App\Models\User;
use App\Services\JekoGateway;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Plans\PricingGridTestCase;

/**
 * Depuis novembre 2026, Jèko refuse business_onboarding sans le KYC niveau 0 complet (422 :
 * birthDate, nationality, categoryActivity, estimatedRevenueLow…). Les demandes restaient
 * « Approuvé » au lieu de « Intégré ». Le commerce complète désormais son dossier.
 */
class KycOnboardingTest extends PricingGridTestCase
{
    private const KYC_FORM = [
        'owner_first_name' => 'Awa', 'owner_last_name' => 'Koné', 'owner_sex' => 'F',
        'owner_birth_date' => '1990-01-15', 'owner_birth_place' => 'Daloa',
        'owner_nationality' => 'CIV', 'owner_country_of_residence' => 'CIV',
        'owner_city' => 'Daloa', 'owner_municipality' => 'Lobia', 'owner_address' => 'Rue 12',
        'business_category' => 'food', 'business_category_activity' => 'restaurant',
        'business_address' => 'Marché central', 'business_city' => 'daloa', 'business_municipality' => 'lobia',
        'revenue_range' => '2000000-5000000',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $setting = new SystemPaymentSetting(['gateway' => 'jeko_normal', 'is_active' => true, 'mode' => 'production', 'merchant_id' => 'sp-key-id']);
        $setting->setEncryptedApiKey('sp-key');
        $setting->save();
    }

    private function subMerchant(array $attributes = []): JekoSubMerchant
    {
        $restaurant = $this->subscribedRestaurant('essentiel');

        return JekoSubMerchant::create(array_merge([
            'restaurant_id' => $restaurant->id,
            'status' => JekoSubMerchantStatus::APPROVED,
            'legal_name' => 'Maquis Awa',
            'business_type' => 'restaurant',
            'mobile_money' => '+2250700000011',
            'mobile_money_operator' => 'wave',
        ], $attributes));
    }

    private function completeKyc(): array
    {
        $kyc = self::KYC_FORM;
        unset($kyc['revenue_range']);

        return $kyc + ['estimated_revenue_low' => 2000000, 'estimated_revenue_high' => 5000000];
    }

    private function fakeJekoSuccess(): void
    {
        Http::fake([
            '*/service_providers/business_onboarding' => Http::response(['business' => ['id' => 'biz-1', 'name' => 'Maquis Awa', 'reference' => 'BIZ-1'], 'serviceProviderMemberId' => 'm-1'], 201),
            '*/service_providers/business_api_keys' => Http::response(['id' => 'key-1', 'key' => 'secret', 'businessId' => 'biz-1'], 201),
            '*/service_providers/activities' => Http::response([['id' => 'food', 'name' => 'Restauration', 'activities' => [['id' => 'restaurant', 'name' => 'Restaurant']]]]),
            '*/service_providers/locations' => Http::response([['id' => 'daloa', 'name' => 'Daloa', 'municipalities' => [['id' => 'lobia', 'name' => 'Lobia']]]]),
        ]);
    }

    public function test_onboarding_sends_every_field_required_by_jeko(): void
    {
        $this->fakeJekoSuccess();
        $sub = $this->subMerchant(['kyc' => $this->completeKyc()]);

        $result = app(JekoGateway::class)->forPlatform()->integrateSubMerchant($sub);

        $this->assertTrue($result['success']);
        Http::assertSent(function (HttpRequest $request) {
            if (!str_ends_with($request->url(), '/business_onboarding')) {
                return false;
            }
            $owner = $request['owner'];
            $business = $request['business'];

            return $owner['birthDate'] === '1990-01-15' && $owner['sex'] === 'F'
                && $owner['nationality'] === 'CIV' && $owner['countryOfResidence'] === 'CIV'
                && $owner['municipality'] === 'Lobia' && $owner['firstName'] === 'Awa'
                && $business['categoryActivity'] === 'restaurant' && $business['city'] === 'daloa'
                && $business['estimatedRevenueLow'] === 2000000 && $business['estimatedRevenueHigh'] === 5000000;
        });
    }

    public function test_incomplete_file_is_not_sent_to_jeko(): void
    {
        Http::fake();
        $sub = $this->subMerchant();

        $result = app(JekoGateway::class)->forPlatform()->integrateSubMerchant($sub);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Date de naissance', $result['error']);
        Http::assertNothingSent();
    }

    public function test_jeko_rejection_lists_the_refused_fields(): void
    {
        Http::fake(['*/business_onboarding' => Http::response(['errors' => [['field' => 'owner.birthDate'], ['field' => 'business.city']]], 422)]);
        $sub = $this->subMerchant(['kyc' => $this->completeKyc()]);

        $result = app(JekoGateway::class)->forPlatform()->integrateSubMerchant($sub);

        $this->assertSame('Jèko refuse ces champs : owner.birthDate, business.city', $result['error']);
    }

    public function test_business_completes_its_file_and_approved_request_gets_integrated(): void
    {
        $this->fakeJekoSuccess();
        $sub = $this->subMerchant();
        $admin = $this->adminOf($sub->restaurant);

        $this->actingAs($admin)->get(route('restaurant.jeko.onboarding'))
            ->assertOk()->assertSee('Complétez votre dossier Jèko')->assertSee('Lobia');

        $this->actingAs($admin)->post(route('restaurant.jeko.kyc'), ['kyc' => self::KYC_FORM])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $sub->refresh();
        $this->assertSame(JekoSubMerchantStatus::INTEGRATED, $sub->status);
        $this->assertSame('biz-1', $sub->jeko_merchant_id);
        $this->assertSame(2000000, $sub->kyc['estimated_revenue_low']);
    }

    public function test_owner_must_be_an_adult(): void
    {
        Http::fake();
        $sub = $this->subMerchant();

        $this->actingAs($this->adminOf($sub->restaurant))
            ->post(route('restaurant.jeko.kyc'), ['kyc' => ['owner_birth_date' => now()->subYears(10)->toDateString()] + self::KYC_FORM])
            ->assertSessionHasErrors('kyc.owner_birth_date');
    }

    public function test_admin_cannot_approve_an_incomplete_file_and_can_retry_a_complete_one(): void
    {
        $this->fakeJekoSuccess();
        $superAdmin = User::factory()->create(['role' => UserRole::SUPER_ADMIN]);

        $pending = $this->subMerchant(['status' => JekoSubMerchantStatus::PENDING]);
        $this->actingAs($superAdmin)->post(route('super-admin.jeko.approve', $pending))
            ->assertSessionHas('error');
        $this->assertSame(JekoSubMerchantStatus::PENDING, $pending->fresh()->status);

        $approved = $this->subMerchant(['kyc' => $this->completeKyc()]);
        $this->actingAs($superAdmin)->get(route('super-admin.jeko.show', $approved))
            ->assertOk()->assertSee('Relancer l');
        $this->actingAs($superAdmin)->post(route('super-admin.jeko.retry', $approved))
            ->assertSessionHas('success');
        $this->assertSame(JekoSubMerchantStatus::INTEGRATED, $approved->fresh()->status);
    }
}
