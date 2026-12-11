<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\Messages\MailMessage;

final class MediFlowVerifyEmail extends VerifyEmail
{
    public function toMail($notifiable)
    {
        $verificationUrl = $this->verificationUrl($notifiable);

        return (new MailMessage)
            ->subject('Verifica tu correo en MediFlow')
            ->theme('mediflow')
            ->markdown('mail.auth.verify-email', [
                'userName' => (string) $notifiable->name,
                'verificationUrl' => $verificationUrl,
            ]);
    }
}
