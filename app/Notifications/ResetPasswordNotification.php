<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * E-mail de réinitialisation du mot de passe, en français.
 * Envoyé tout de suite (pas de file d'attente) : l'utilisateur attend le lien.
 */
class ResetPasswordNotification extends Notification
{
    public function __construct(
        protected string $token
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = route('password.reset', [
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ]);

        $expire = config('auth.passwords.' . config('auth.defaults.passwords', 'users') . '.expire', 60);

        return (new MailMessage)
            ->subject('Réinitialisez votre mot de passe MenuPro')
            ->view('emails.password-reset', [
                'url' => $url,
                'expire' => $expire,
                'notifiable' => $notifiable,
            ]);
    }
}
