<?php

namespace App\Notifications;

use App\Models\Company;
use App\Support\MailBrand;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * What happened to the company's KEMP subscription, told to the people who pay
 * for it (the owner and the admins). Sent by App\Services\BillingNotifier.
 *
 * Kinds:
 *   payment_received  a renewal (or a late payment) went through
 *   payment_failed    a renewal failed; the grace week has started
 *   suspended         paused: unpaid after the grace week, or by the platform
 *   reactivated       back on after a pause
 *   cancel_scheduled  the admin cancelled; it works until the paid year ends
 *   ended             the subscription has ended; data kept for a while
 */
class CompanyBillingNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public const KINDS = ['payment_received', 'payment_failed', 'suspended', 'reactivated', 'cancel_scheduled', 'ended'];

    public $tries = 3;

    /**
     * @param  array{amount?: ?string, invoice_url?: ?string, date?: ?string}  $details
     */
    public function __construct(public Company $company, public string $kind, public array $details = []) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $vars = [
            'app'     => config('app.name'),
            'company' => $this->company->name,
            'name'    => $notifiable->name ?? '',
            'date'    => $this->details['date']
                ?? $this->company->paid_until?->timezone($this->company->tz())->format('M j, Y')
                ?? '—',
            'amount'  => $this->details['amount'] ?? '',
            'days'    => (int) config('billing.grace_days', 7),
            'keep'    => (int) config('billing.purge_after_days', 90),
        ];
        $k = "notifications.billing_notice.{$this->kind}";

        $mail = MailBrand::subscription(new MailMessage, $this->company)
            ->subject(__("{$k}.subject", $vars))
            ->greeting(__('notifications.billing_notice.greeting', $vars))
            ->line(__("{$k}.line", $vars));

        if (($vars['amount'] ?? '') !== '' && $this->kind === 'payment_received') {
            $mail->line(__('notifications.billing_notice.amount', $vars));
        }

        if ($this->kind === 'payment_failed' || $this->kind === 'suspended') {
            $mail->error();
        }

        $mail->action(__("{$k}.action", $vars), route('billing.show'));

        // A receipt only belongs on an email about money that arrived.
        if (! empty($this->details['invoice_url']) && in_array($this->kind, ['payment_received', 'reactivated'], true)) {
            $mail->line(new \Illuminate\Support\HtmlString(
                '<a href="' . e($this->details['invoice_url']) . '">' . e(__('notifications.billing_notice.invoice', $vars)) . '</a>'
            ));
        }

        return $mail->line(__('notifications.billing_notice.app', $vars));
    }
}
