<?php

namespace Tests\Feature\Security;

use App\Enums\DeliveryStatus;
use App\Enums\UserRole;
use App\Models\Delivery;
use App\Models\DeliveryDriver;
use App\Models\Ingredient;
use App\Models\Order;
use App\Models\Supplier;
use App\Models\User;
use App\Support\PrivateDocuments;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Plans\PricingGridTestCase;

/**
 * Second passage sécurité : pièces d'identité hors du dossier public (liens signés qui
 * expirent), code de livraison limité en essais, fournisseurs sans restaurant_id injectable,
 * filtre commerce basé sur le compte connecté.
 */
class PrivateDocumentsAndApiTest extends PricingGridTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
    }

    public function test_identity_documents_are_stored_privately_and_served_by_expiring_signed_links(): void
    {
        $path = PrivateDocuments::store(UploadedFile::fake()->image('cni.jpg'), 'drivers/cni');

        Storage::disk('local')->assertExists($path);
        Storage::disk('public')->assertMissing($path);

        $url = PrivateDocuments::url($path);
        $this->get($url)->assertOk()->assertHeader('Cache-Control', 'max-age=0, no-store, private');

        // Lien modifié ou sans signature : refusé
        $this->get(str_replace('signature=', 'signature=x', $url))->assertForbidden();
        $this->get(route('private-documents.show', ['p' => 'ZHJpdmVycy9jbmk']))->assertForbidden();

        // Lien expiré
        $this->travel(PrivateDocuments::LINK_MINUTES + 1)->minutes();
        $this->get($url)->assertForbidden();
    }

    public function test_only_supporting_documents_can_be_served(): void
    {
        $this->assertFalse(PrivateDocuments::isAllowed('../.env'));
        $this->assertFalse(PrivateDocuments::isAllowed('restaurants/1/logo/a.webp'));
        $this->assertFalse(PrivateDocuments::isAllowed('drivers/photos/a.jpg'));
        $this->assertTrue(PrivateDocuments::isAllowed('restaurants/1/documents/rccm/a.pdf'));
        $this->assertTrue(PrivateDocuments::isAllowed('crm/agents/4/id/a.jpg'));
    }

    public function test_legacy_public_documents_stay_readable_and_are_moved_by_the_command(): void
    {
        Storage::disk('public')->put('drivers/cni/ancien.jpg', 'image');
        DeliveryDriver::factory()->create(['cni_photo_path' => 'drivers/cni/ancien.jpg']);

        $this->get(PrivateDocuments::url('drivers/cni/ancien.jpg'))->assertOk();

        $this->artisan('documents:securiser', ['--dry-run' => true])->assertSuccessful();
        Storage::disk('public')->assertExists('drivers/cni/ancien.jpg');

        $this->artisan('documents:securiser')->assertSuccessful();
        Storage::disk('public')->assertMissing('drivers/cni/ancien.jpg');
        Storage::disk('local')->assertExists('drivers/cni/ancien.jpg');
        $this->get(PrivateDocuments::url('drivers/cni/ancien.jpg'))->assertOk();
    }

    public function test_driver_registration_keeps_id_documents_out_of_public_storage(): void
    {
        $this->postJson('/api/v1/driver/auth/register', [
            'name' => 'Koné Livreur', 'phone' => '0700000077', 'password' => 'secret123',
            'password_confirmation' => 'secret123', 'city' => 'Daloa', 'vehicle_type' => 'moto',
            'cni_number' => 'CI0012345', 'cni_photo' => UploadedFile::fake()->image('cni.jpg'),
            'license_photo' => UploadedFile::fake()->image('permis.jpg'),
        ])->assertCreated();

        $driver = DeliveryDriver::firstOrFail();
        Storage::disk('local')->assertExists($driver->cni_photo_path);
        Storage::disk('public')->assertMissing($driver->cni_photo_path);
        Storage::disk('local')->assertExists($driver->license_photo_path);
    }

    public function test_delivery_code_is_locked_after_five_wrong_attempts(): void
    {
        $user = User::factory()->create(['role' => UserRole::DELIVERY_DRIVER]);
        $driver = DeliveryDriver::factory()->create(['user_id' => $user->id]);
        $restaurant = $this->subscribedRestaurant('essentiel');
        $order = Order::factory()->create(['restaurant_id' => $restaurant->id]);
        $order->forceFill(['verification_code' => '4821'])->saveQuietly();
        $delivery = Delivery::factory()->create([
            'order_id' => $order->id, 'restaurant_id' => $restaurant->id,
            'driver_id' => $driver->id, 'status' => DeliveryStatus::DELIVERING,
        ]);
        $url = "/api/v1/driver/deliveries/{$delivery->id}/verify-code";
        $token = $user->createToken('driver-app')->plainTextToken;

        foreach (range(1, 5) as $i) {
            $this->withToken($token)->postJson($url, ['code' => '000' . $i])->assertStatus(422);
        }

        // Même le bon code est refusé une fois la limite atteinte
        $this->withToken($token)->postJson($url, ['code' => '4821'])->assertStatus(429);
    }

    public function test_supplier_cannot_be_moved_to_another_business(): void
    {
        $restaurant = $this->subscribedRestaurant('gold');
        $other = $this->subscribedRestaurant('gold');
        $admin = $this->adminOf($restaurant);

        $this->actingAs($admin)->post(route('restaurant.stock.fournisseurs.store'), [
            'name' => 'Grossiste Daloa', 'restaurant_id' => $other->id,
        ]);

        $supplier = Supplier::withoutGlobalScopes()->firstOrFail();
        $this->assertSame($restaurant->id, (int) $supplier->restaurant_id);

        $this->actingAs($admin)->put(route('restaurant.stock.fournisseurs.update', $supplier), [
            'name' => 'Grossiste Daloa', 'restaurant_id' => $other->id,
        ]);
        $this->assertSame($restaurant->id, (int) $supplier->fresh()->restaurant_id);
    }

    public function test_business_filter_follows_the_logged_in_account_not_the_session(): void
    {
        $mine = $this->subscribedRestaurant('gold');
        $other = $this->subscribedRestaurant('gold');
        Ingredient::withoutGlobalScopes()->forceCreate(['restaurant_id' => $other->id, 'name' => 'Sel', 'unit' => 'kg']);

        $this->actingAs($this->adminOf($mine));
        session(['current_restaurant_id' => $other->id]);

        $this->assertSame(0, Ingredient::count());
    }
}
