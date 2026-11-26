<?php

namespace App\Notifications;

use App\Models\Company;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** "Your payment arrived, here is the web panel" — to the company owner after the first payment. */
class CompanyReady extends Notification implements ShouldQueue
{
    use Queueable;

    public $tries = 3;

    public function __construct(public Company $company) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $app = config('app.name');

        return \App\Support\MailBrand::subscription(new MailMessage, $this->company)
            ->subject(__('notifications.company_ready.subject', ['company' => $this->company->name, 'app' => $app]))
            ->greeting(__('notifications.company_ready.greeting', ['name' => $notifiable->name]))
            ->line(__('notifications.company_ready.line', [
                'company' => $this->company->name,
                'date'    => $this->company->paid_until?->timezone($this->company->tz())->format('M j, Y') ?? '—',
            ]))
            ->action(__('notifications.company_ready.panel'), route('login'))
            ->line(__('notifications.company_ready.app', ['app' => $app]));
    }
}
