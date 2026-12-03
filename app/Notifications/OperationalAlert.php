<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class OperationalAlert extends Notification
{
    /**
     * @param  list<array{id: string, message: string}>  $failures
     */
    public function __construct(
        public readonly string $status,
        public readonly array $failures = [],
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = (string) config('app.name', 'SIGES');
        $recovered = $this->status === 'recovered';
        $mail = (new MailMessage)
            ->subject($recovered ? "{$name}: monitoramento recuperado" : "{$name}: alerta operacional")
            ->line($recovered
                ? 'Os controles operacionais do SIGES voltaram ao estado saudável.'
                : 'O monitoramento do SIGES detectou controles em estado crítico.');

        foreach ($this->failures as $failure) {
            $mail->line("{$failure['id']}: {$failure['message']}");
        }

        return $mail->line('Consulte o journal do serviço siges-monitor para o diagnóstico completo.');
    }

    /**
     * @return array{status: string, failures: list<array{id: string, message: string}>}
     */
    public function toArray(object $notifiable): array
    {
        return ['status' => $this->status, 'failures' => $this->failures];
    }
}
