<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class PasswordRecoveryVerified extends Notification
{
    use Queueable;

    public function __construct(
        private readonly int $requestId,
        private readonly int $clientId,
        private readonly string $clientName,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'password_recovery',
            'request_id' => $this->requestId,
            'client_id' => $this->clientId,
            'client_name' => $this->clientName,
            'message' => 'La demande de mot de passe oublié a été vérifiée. Générez un nouveau mot de passe provisoire.',
        ];
    }
}
