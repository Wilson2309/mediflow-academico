<?php

namespace App\Notifications;

use App\Models\UserInvitation;
use App\Support\Identity\ClinicalInvitationRoles;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class UserInvitationNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly UserInvitation $invitation,
        private readonly string $rawToken,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $role = ClinicalInvitationRoles::label((string) $this->invitation->role?->name);

        return (new MailMessage)
            ->subject('Invitación para acceder a MediFlow')
            ->greeting('Hola, '.$this->invitation->name)
            ->line('Has sido invitado a formar parte de '.$this->invitation->clinic?->name.' en MediFlow.')
            ->line('Rol asignado: '.$role.'.')
            ->line('La invitación vence el '.$this->invitation->expires_at->timezone(config('app.timezone'))->format('d/m/Y H:i').'.')
            ->action('Aceptar invitación', route('invitations.consume', ['token' => $this->rawToken]))
            ->line('Si no esperabas esta invitación, puedes ignorar este mensaje.');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'invitation_id' => $this->invitation->id,
        ];
    }
}
