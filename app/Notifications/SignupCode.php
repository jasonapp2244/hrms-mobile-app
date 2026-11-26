<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The 6-digit code that confirms a self-service sign-up owns its email.
 *
 * Sent at once rather than queued: the person is looking at a "type the code"
 * screen, and a stalled worker would leave them there with nothing arriving.
 */
class SignupCode extends Notification
{
    public function __construct(
        public string $code,
        public string $name,
        public string $company,
        public int $minutes,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $app = config('app.name');

        return (new MailMessage)
            ->subject(__('notifications.signup_code.subject', ['app' => $app]))
            ->greeting(__('notifications.signup_code.greeting', ['name' => $this->name]))
            ->line(__('notifications.signup_code.line', ['company' => $this->company, 'app' => $app]))
            ->line('**' . trim(chunk_split($this->code, 3, ' ')) . '**')
            ->line(__('notifications.signup_code.expiry', ['minutes' => $this->minutes]))
            ->line(__('notifications.signup_code.ignore'));
    }
}
