<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class EmailPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_forgot_password_page_shows_email_form(): void
    {
        $this->get(route('password.request'))
            ->assertOk()
            ->assertSee('Adresse e-mail')
            ->assertDontSee('Recevoir un code WhatsApp');
    }

    public function test_reset_link_is_sent_in_french_and_lets_user_change_password(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'awa@example.com']);

        $this->post(route('password.email'), ['email' => 'awa@example.com'])
            ->assertSessionHas('status');

        $token = null;
        Notification::assertSentTo($user, ResetPasswordNotification::class, function ($notification) use ($user, &$token) {
            $mail = $notification->toMail($user);
            $this->assertSame('Réinitialisez votre mot de passe MenuPro', $mail->subject);
            $this->assertStringContainsString('Choisir un nouveau mot de passe', $mail->render());
            $token = (fn () => $this->token)->call($notification);

            return true;
        });

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => 'awa@example.com',
            'password' => 'NouveauMdp2026!',
            'password_confirmation' => 'NouveauMdp2026!',
        ])->assertRedirect(route('login'));

        $this->assertTrue(Hash::check('NouveauMdp2026!', $user->fresh()->password));
    }
}
