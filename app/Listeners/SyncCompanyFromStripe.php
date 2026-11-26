<?php

namespace App\Listeners;

use App\Models\Company;
use App\Models\CompanyPayment;
use App\Models\Plan;
use App\Services\Billing;
use App\Services\BillingNotifier;
use App\Services\CompanyAccess;
use App\Services\PaymentRecorder;
use App\Services\StripeGateway;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Events\WebhookReceived;

/**
 * Turn Stripe's word into a company status.
 *
 * Cashier's own controller keeps its `subscriptions` table in step; this
 * listens to the same verified webhook and moves `companies.status` through
 * CompanyAccess — the only place it is ever written.
 *
 * It also keeps the company's plan and employee count ("seats") in step with
 * what Stripe actually bills, and writes every invoice into the platform
 * owner's payments log (App\Services\PaymentRecorder).
 *
 * Idempotent twice over. Stripe delivers an event at least once and sometimes
 * more, so a seen event id is skipped; and every transition is a "set to",
 * never a "toggle", so replaying one could not flip a company back anyway.
 */
class SyncCompanyFromStripe
{
    public function __construct(
        private CompanyAccess $access,
        private Billing $billing,
        private BillingNotifier $notifier,
        private PaymentRecorder $payments,
        private StripeGateway $stripe,
    ) {}

    public function handle(WebhookReceived $event): void
    {
        $payload = $event->payload;
        $id = $payload['id'] ?? null;

        // Remember an event for a week: far longer than Stripe's retry window.
        if ($id !== null && ! Cache::add("stripe:event:{$id}", true, now()->addDays(7))) {
            return;
        }

        $object = $payload['data']['object'] ?? [];
        $company = Cashier::findBillable($object['customer'] ?? null);

        if (! $company instanceof Company) {
            return;
        }

        match ($payload['type'] ?? '') {
            // invoice.paid only: payment_succeeded fires for the same invoice too.
            'invoice.paid'                              => $this->paid($company, $object),
            'invoice.payment_failed'                    => $this->failed($company, $object),
            'customer.subscription.deleted'             => $this->ended($company),
            'customer.subscription.created'             => $this->syncSeats($company, $object),
            'customer.subscription.updated'             => $this->updated($company, $object, $payload['data']['previous_attributes'] ?? []),
            'charge.refunded'                           => $this->refunded($company, $object),
            // Stripe sends invoice.payment_failed first for a 3-D Secure card;
            // this follows and says it is waiting on the customer, not declined.
            'invoice.payment_action_required'           => $this->payments->markUnpaid($object, CompanyPayment::STATUS_ACTION,
                'Waiting for the customer to confirm the payment with their bank.'),
            'invoice.voided'                            => $this->payments->markUnpaid($object, CompanyPayment::STATUS_VOID,
                'Cancelled — nothing was charged.'),
            'checkout.session.completed',
            'checkout.session.expired'                  => $this->billing->forgetCheckout($company),
            default                                     => null,
        };
    }

    private function paid(Company $company, array $invoice): void
    {
        // Only subscription invoices extend access; a one-off charge does not.
        if (! $this->isSubscriptionInvoice($invoice)) {
            return;
        }

        $this->billing->forgetCheckout($company);
        $payment = $this->payments->fromInvoice($company, $invoice, CompanyPayment::STATUS_PAID);

        // Added employees or a plan change, paid mid-year: the company was
        // already paid up and stays exactly as it is — same status, same
        // renewal date. Only the owner of KEMP hears about it.
        if (($invoice['billing_reason'] ?? '') === 'subscription_update') {
            $this->notifier->seatsPaid($company, $payment);

            return;
        }

        // The emails to both sides (first payment, renewal, back from a pause)
        // go out from CompanyAccess, with the receipt details from here.
        $this->access->markPaid($company, $this->periodEnd($invoice), Company::BILLING_STRIPE, [
            'amount'      => $this->amount($invoice),
            'invoice_url' => $invoice['hosted_invoice_url'] ?? null,
        ]);
    }

    /**
     * customer.subscription.updated: only the moment the admin cancels (in the
     * Customer Portal) matters here. Access does not change yet — it runs to
     * the end of the paid year, when customer.subscription.deleted arrives.
     */
    private function updated(Company $company, array $subscription, array $previous): void
    {
        $this->syncSeats($company, $subscription);
        $this->discardUnpaidChange($subscription, $previous);

        $cancelling = ($subscription['cancel_at_period_end'] ?? false) === true || ! empty($subscription['cancel_at']);
        $justNow = array_key_exists('cancel_at_period_end', $previous) || array_key_exists('cancel_at', $previous);

        if (! $cancelling || ! $justNow || $company->isComplimentary()) {
            return;
        }

        $end = $subscription['cancel_at']
            ?? $subscription['current_period_end']
            ?? $subscription['items']['data'][0]['current_period_end']
            ?? null;
        $endsOn = $end
            ? Carbon::createFromTimestamp((int) $end)->timezone($company->tz())->format('M j, Y')
            : ($company->paid_until?->timezone($company->tz())->format('M j, Y') ?? '—');

        // Cancel, undo, cancel again: one email per end date.
        if (Cache::add("billing:cancel-notice:{$company->id}:{$endsOn}", true, now()->addDays(400))) {
            $this->notifier->cancellationScheduled($company, $endsOn);
        }
    }

    /** "$499.00" from an invoice's smallest-unit amount, or null. */
    private function amount(array $invoice): ?string
    {
        $cents = $invoice['amount_paid'] ?? $invoice['total'] ?? null;

        if ($cents === null) {
            return null;
        }

        $currency = strtoupper((string) ($invoice['currency'] ?? 'usd'));

        return ($currency === 'USD' ? '$' : $currency . ' ') . number_format(((int) $cents) / 100, 2);
    }

    private function failed(Company $company, array $invoice): void
    {
        if (! $this->isSubscriptionInvoice($invoice)) {
            return;
        }

        $payment = $this->payments->fromInvoice($company, $invoice, CompanyPayment::STATUS_FAILED);

        // An add-employees (or plan change) charge that fails changes nothing:
        // Stripe applies the change only once it is paid, and the company is
        // still paid up for its year. It must not start a grace week.
        if (($invoice['billing_reason'] ?? '') === 'subscription_update') {
            // No automatic retry: once Stripe drops the pending change, a
            // retry would charge for employees that are never added. The
            // admin pays on the hosted page (still valid) or tries again.
            if (! empty($invoice['id'])) {
                $this->quietly(fn () => $this->stripe->stopAutomaticRetries($invoice['id']), "stop retries {$invoice['id']}");
            }
            $this->notifier->seatsFailed($company, $payment);

            return;
        }

        // A first payment that fails leaves a sign-up where it was: still
        // pending. Only a *renewal* failing puts a paying company into grace.
        $this->access->markPastDue($company);
    }

    /**
     * The plan and employee count Stripe bills, onto the company.
     *
     * Only for KEMP plan prices — which carry `plan_id` / `company_id` in
     * their metadata. A subscription on the old flat yearly price (quantity 1)
     * must not turn "unlimited" into a one-employee limit. And not while a
     * change waits for payment (`pending_update`): Stripe still bills the old
     * items until then.
     */
    private function syncSeats(Company $company, array $subscription): void
    {
        if (! empty($subscription['pending_update'])) {
            return;
        }

        $item = $subscription['items']['data'][0] ?? null;
        $price = is_array($item['price'] ?? null) ? $item['price'] : null;
        $meta = $price['metadata'] ?? [];

        if ($item === null || $price === null || (empty($meta['plan_id']) && empty($meta['company_id']))) {
            return;
        }

        $planId = ! empty($meta['plan_id']) && Plan::whereKey((int) $meta['plan_id'])->exists()
            ? (int) $meta['plan_id']
            : $company->plan_id;

        $company->forceFill([
            'plan_id'          => $planId,
            'seats'            => (int) ($item['quantity'] ?? 1),
            'seat_price_cents' => isset($price['unit_amount']) ? (int) $price['unit_amount'] : $company->seat_price_cents,
        ])->save();
    }

    /**
     * A pending add-employees / plan change just ended. Paid: the invoice is
     * paid and nothing is left to do. Expired unpaid: its invoice is still
     * open and payable, and paying it now would buy nothing — void it, and
     * say so on the payments row.
     */
    private function discardUnpaidChange(array $subscription, array $previous): void
    {
        if (empty($previous['pending_update']) || ! empty($subscription['pending_update'])) {
            return;
        }

        $invoiceId = is_array($subscription['latest_invoice'] ?? null)
            ? ($subscription['latest_invoice']['id'] ?? null)
            : ($subscription['latest_invoice'] ?? null);

        if (! is_string($invoiceId) || $invoiceId === '') {
            return;
        }

        $voided = $this->quietly(fn () => $this->stripe->voidIfOpen($invoiceId), "void {$invoiceId}");

        if ($voided === true) {
            $this->payments->markUnpaid(['id' => $invoiceId], CompanyPayment::STATUS_VOID,
                'Not paid in time — the change was cancelled and nothing was charged.');
        }
    }

    /** A Stripe call that must not fail the webhook; logged when it does. */
    private function quietly(callable $call, string $what): mixed
    {
        try {
            return $call();
        } catch (\Throwable $e) {
            Log::warning("Stripe call failed in webhook: {$what}", ['error' => $e->getMessage()]);

            return null;
        }
    }

    private function refunded(Company $company, array $charge): void
    {
        if ($payment = $this->payments->refund($charge)) {
            $this->notifier->refunded($company, $payment);
        }
    }

    private function ended(Company $company): void
    {
        // Complimentary companies are not on Stripe's clock.
        if ($company->isComplimentary()) {
            return;
        }

        $this->access->cancel($company);
    }

    private function isSubscriptionInvoice(array $invoice): bool
    {
        return ! empty($invoice['subscription'])
            || ! empty($invoice['parent']['subscription_details']['subscription'] ?? null)
            || in_array($invoice['billing_reason'] ?? '', ['subscription_create', 'subscription_cycle', 'subscription_update'], true);
    }

    /** The end of the period this invoice paid for — the line's period end. */
    private function periodEnd(array $invoice): ?Carbon
    {
        $end = $invoice['lines']['data'][0]['period']['end'] ?? $invoice['period_end'] ?? null;

        return $end ? Carbon::createFromTimestamp((int) $end) : null;
    }
}
