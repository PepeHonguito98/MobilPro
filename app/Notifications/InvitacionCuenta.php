<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Etapa 16A: invitación a una cuenta creada desde Administración → Usuarios. Lleva un
 * enlace para elegir la contraseña (token de restablecimiento de Laravel, de un solo uso
 * y con vencimiento). Nunca incluye una contraseña.
 */
class InvitacionCuenta extends Notification
{
    use Queueable;

    public function __construct(protected string $token, protected string $invitadoPor) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = route('password.reset', ['token' => $this->token, 'email' => $notifiable->email, 'invitacion' => 1]);
        $minutos = (int) config('auth.passwords.users.expire', 60);

        return (new MailMessage)
            ->subject('Tu cuenta en MobilPro')
            ->greeting('¡Hola, '.$notifiable->name.'!')
            ->line($this->invitadoPor.' te creó una cuenta en MobilPro.')
            ->line('Para empezar, elegí tu contraseña con el botón de abajo. Al hacerlo, tu email queda confirmado.')
            ->action('Elegir mi contraseña', $url)
            ->line("El enlace vence en {$minutos} minutos. Si vence, pedile al administrador que te lo envíe de nuevo.")
            ->line('Si no esperabas este correo, podés ignorarlo.')
            ->salutation('Saludos, MobilPro');
    }
}
