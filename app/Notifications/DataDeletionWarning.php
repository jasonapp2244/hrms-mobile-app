<?php

namespace App\Notifications;

use App\Models\Company;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "Your company's data will be deleted on <date>" — to the owner and every
 * admin of a cancelled company, on each of `billing.purge_warnings` days.
 * Sent from KEMP itself, not in the company's name: it is KEMP's decision and
 * KEMP's deadline.
 */
class DataDeletionWarning extends Notification implements ShouldQueue
{
    use Queueable;

    public $tries = 3;

    public function __construct(public Company $company, public string $deleteOn) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $vars = ['app' => config('app.name'), 'company' => $this->company->name, 'date' => $this->deleteOn];

        return (new MailMessage)
            ->subject(__('notifications.data_deletion.subject', $vars))
            ->greeting(__('notifications.greeting', ['name' => $notifiable->name]))
            ->line(__('notifications.data_deletion.line', $vars))
            ->line(__('notifications.data_deletion.keep', $vars))
            ->action(__('notifications.data_deletion.action'), route('billing.show'));
    }
}
