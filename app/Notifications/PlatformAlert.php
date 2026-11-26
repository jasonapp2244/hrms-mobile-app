<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A heads-up to the KEMP owner (the platform admins) about a customer company:
 * a new sign-up, money in, a failed card, a pause, a cancellation, a purge.
 * Sent by App\Services\BillingNotifier, never for something a platform admin
 * just did themselves.
 *
 * Carries plain values rather than the Company: a purge alert is sent after
 * the company row is gone, and the queue would fail to restore a deleted model.
 */
class PlatformAlert extends Notification implements ShouldQueue
{
    use Queueable;

    public const KINDS = [
        'signup', 'first_payment', 'renewal_paid', 'paid_reactivated', 'payment_failed',
        'suspended', 'cancel_scheduled', 'ended', 'purged',
        'seats_paid', 'plan_changed', 'seats_failed', 'refunded', 'manual_payment',
    ];

    public $tries = 3;

    /**
     * @param  array{company_id: int, company: string, owner?: ?string, amount?: ?string, date?: ?string, reason?: ?string, before?: mixed, after?: mixed, plan?: ?string, method?: ?string, recorder?: ?string}  $details
     */
    public function __construct(public string $kind, public array $details) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $vars = [
            'app'     => config('app.name'),
            'company' => $this->details['company'],
            'owner'   => $this->details['owner'] ?? '—',
            'amount'  => $this->details['amount'] ?? '—',
            'date'    => $this->details['date'] ?? '—',
            'reason'  => $this->details['reason'] ?? '—',
            'before'  => $this->details['before'] ?? '—',
            'after'   => $this->details['after'] ?? '—',
            'plan'    => $this->details['plan'] ?? '—',
            'method'  => $this->details['method'] ?? '—',
            'recorder' => $this->details['recorder'] ?? '—',
        ];
        $k = "notifications.platform_alert.{$this->kind}";

        $headline = __("{$k}.subject", $vars);

        $mail = (new MailMessage)
            ->subject('[' . $vars['app'] . '] ' . $headline)
            ->greeting($headline)
            ->line(__("{$k}.line", $vars))
            ->line(__('notifications.platform_alert.owner', $vars));

        if ($this->kind === 'purged') {
            return $mail;
        }

        return $mail->action(
            __('notifications.platform_alert.action'),
            route('platform.companies.show', $this->details['company_id']),
        );
    }
}
