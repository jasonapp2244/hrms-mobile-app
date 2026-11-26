<?php

namespace App\Notifications;

use App\Models\Company;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Billing reminders from the daily sweep, to the company owner:
 * `renewal` (30 and 7 days before the yearly charge) and `unpaid`
 * (a sign-up that has not paid yet).
 */
class BillingReminder extends Notification implements ShouldQueue
{
    use Queueable;

    public $tries = 3;

    public function __construct(public Company $company, public string $kind) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $app = config('app.name');
        $date = $this->company->paid_until?->timezone($this->company->tz())->format('M j, Y') ?? '—';
        $vars = [
            'app'     => $app,
            'company' => $this->company->name,
            'date'    => $date,
            'days'    => config('billing.unpaid_signup_days'),
        ];

        return (new MailMessage)
            ->subject(__("notifications.billing_reminder.subject_{$this->kind}", $vars))
            ->line(__("notifications.billing_reminder.line_{$this->kind}", $vars))
            ->action(__('notifications.billing_reminder.action'), route('billing.show'));
    }
}
