<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\SystemSetting;
use App\Models\User;
use App\Support\ApiTokens;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * Jetons d'application (expiration glissante, révocation) et secrets du back-office
 * (chiffrés en base, jamais renvoyés dans la page des paramètres).
 */
class TokensAndSecretsTest extends TestCase
{
    use RefreshDatabase;

    private function customerToken(User $user): string
    {
        return $user->createToken('customer-app')->plainTextToken;
    }

    public function test_an_idle_token_is_refused_and_an_active_one_is_kept(): void
    {
        config(['security.api_token_idle_days' => 90]);
        $user = User::factory()->create();
        $plain = $this->customerToken($user);

        $this->withToken($plain)->getJson('/api/v1/client/auth/me')->assertOk();

        PersonalAccessToken::query()->update(['last_used_at' => now()->subDays(91)]);
        $this->app['auth']->forgetGuards();
        $this->withToken($plain)->getJson('/api/v1/client/auth/me')->assertUnauthorized();
    }

    public function test_idle_tokens_are_pruned(): void
    {
        $user = User::factory()->create();
        $this->customerToken($user);
        $this->customerToken($user);
        PersonalAccessToken::query()->limit(1)->update(['last_used_at' => now()->subDays(200)]);

        $this->artisan('jetons:nettoyer')->assertSuccessful();
        $this->assertSame(1, PersonalAccessToken::count());
        $this->assertSame(0, ApiTokens::pruneIdle());
    }

    public function test_password_change_or_deactivation_revokes_app_tokens(): void
    {
        $user = User::factory()->create();
        $this->customerToken($user);
        $user->update(['password' => 'nouveau-mot-de-passe']);
        $this->assertSame(0, $user->tokens()->count());

        $this->customerToken($user);
        $user->update(['name' => 'Autre nom']);
        $this->assertSame(1, $user->tokens()->count(), 'une modification ordinaire ne déconnecte pas');

        $user->update(['is_active' => false]);
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_secrets_are_encrypted_at_rest_and_readable_through_the_model(): void
    {
        SystemSetting::set('wave_api_key', 'wave_sn_prod_SECRET', 'string');
        SystemSetting::set('app_name', 'MenuPro', 'string');

        $raw = DB::table('system_settings')->where('key', 'wave_api_key')->first();
        $this->assertSame('encrypted', $raw->type);
        $this->assertStringNotContainsString('SECRET', $raw->value);
        $this->assertSame('wave_sn_prod_SECRET', SystemSetting::get('wave_api_key'));

        $this->assertSame('string', DB::table('system_settings')->where('key', 'app_name')->value('type'));
    }

    public function test_migration_encrypts_existing_plain_secrets(): void
    {
        DB::table('system_settings')->insert([
            'key' => 'smtp_password', 'value' => 'motdepasse-smtp', 'type' => 'string',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        (require database_path('migrations/2026_11_28_100000_encrypt_secret_system_settings.php'))->up();

        $this->assertNotSame('motdepasse-smtp', DB::table('system_settings')->where('key', 'smtp_password')->value('value'));
        $this->assertSame('motdepasse-smtp', SystemSetting::get('smtp_password'));
    }

    public function test_settings_page_never_prints_secrets(): void
    {
        SystemSetting::set('wave_api_key', 'wave_sn_prod_SECRET', 'string');
        SystemSetting::set('firebase_service_account_json', '{"private_key":"-----BEGIN PRIVATE KEY-----XYZ"}', 'string');
        $admin = User::factory()->create(['role' => UserRole::SUPER_ADMIN]);

        $this->actingAs($admin)->get(route('super-admin.settings'))
            ->assertOk()
            ->assertDontSee('wave_sn_prod_SECRET', false)
            ->assertDontSee('BEGIN PRIVATE KEY', false)
            ->assertSee('Enregistré (masqué)', false);
    }
}
