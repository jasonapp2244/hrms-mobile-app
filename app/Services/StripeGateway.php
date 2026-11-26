<?php

namespace App\Services;

use Laravel\Cashier\Cashier;

/**
 * The Stripe calls plans and seats need, and nothing else.
 *
 * One small class so the rest of the code reads as "what" rather than Stripe
 * request shapes, and so the tests can put a fake in its place — none of
 * them may reach Stripe. Checkout, the Customer Portal and invoices still go
 * through Cashier in App\Services\Billing, as before.
 *
 * Every method throws \Stripe\Exception\ApiErrorException when Stripe says no
 * or cannot be reached; callers turn that into a readable message.
 */
class StripeGateway
{
    /**
     * A yearly per-employee price. Stripe prices cannot be changed, so a new
     * price is made whenever the amount changes. `metadata` carries plan_id or
     * company_id, which is how a webhook tells which plan a subscription is on.
     */
    public function createYearlyPrice(int $cents, string $currency, string $productName, array $metadata): string
    {
        return Cashier::stripe()->prices->create([
            'unit_amount'  => $cents,
            'currency'     => strtolower($currency),
            'recurring'    => ['interval' => 'year'],
            'product_data' => ['name' => $productName],
            'metadata'     => array_map('strval', $metadata),
        ])->id;
    }

    /** Stop a replaced price from being sold. Existing subscriptions keep it. */
    public function archivePrice(string $priceId): void
    {
        Cashier::stripe()->prices->update($priceId, ['active' => false]);
    }

    /** What changing the subscription to $quantity × $priceId would charge today, in cents. */
    public function previewChange(string $customerId, string $subscriptionId, string $itemId, string $priceId, int $quantity): int
    {
        $invoice = Cashier::stripe()->invoices->createPreview([
            'customer'             => $customerId,
            'subscription'         => $subscriptionId,
            'subscription_details' => [
                'items'              => [['id' => $itemId, 'price' => $priceId, 'quantity' => $quantity]],
                'proration_behavior' => 'always_invoice',
            ],
        ]);

        return (int) $invoice->amount_due;
    }

    /**
     * Change the subscription's single item.
     *
     * Charging now (more employees, or a bigger plan) uses
     * `pending_if_incomplete`: Stripe applies the change only once the extra
     * invoice is paid, so a declined card leaves the company exactly as it
     * was. Not charging (fewer employees) changes the quantity with no
     * proration — the smaller amount is what the next renewal bills.
     *
     * @return array{paid: bool, invoice_url: ?string}
     */
    public function changeItem(string $subscriptionId, string $itemId, string $priceId, int $quantity, bool $chargeNow): array
    {
        $subscription = Cashier::stripe()->subscriptions->update($subscriptionId, [
            'items'              => [['id' => $itemId, 'price' => $priceId, 'quantity' => $quantity]],
            'proration_behavior' => $chargeNow ? 'always_invoice' : 'none',
            'payment_behavior'   => $chargeNow ? 'pending_if_incomplete' : 'allow_incomplete',
            'expand'             => ['latest_invoice'],
        ]);

        if (! $chargeNow) {
            return ['paid' => true, 'invoice_url' => null];
        }

        $invoice = $subscription->latest_invoice;
        $paid = empty($subscription->pending_update) && ($invoice === null || $invoice->status === 'paid');

        return ['paid' => $paid, 'invoice_url' => $paid ? null : ($invoice->hosted_invoice_url ?? null)];
    }

    /**
     * The PaymentIntent that paid $invoiceId, or null.
     *
     * Since API version 2025-03-31 an invoice no longer carries `charge` or
     * `payment_intent`, and a webhook does not expand `payments`, so the
     * payments log asks for it — a refund can only be matched to its payment
     * through this id.
     */
    public function paymentIntentForInvoice(string $invoiceId): ?string
    {
        $invoice = Cashier::stripe()->invoices->retrieve($invoiceId, ['expand' => ['payments']]);

        foreach ($invoice->payments->data ?? [] as $payment) {
            if (($payment->status ?? null) === 'paid' && ! empty($payment->payment->payment_intent)) {
                return (string) $payment->payment->payment_intent;
            }
        }

        return null;
    }

    /** The invoice a PaymentIntent paid, or null — a refund's way back to its payment. */
    public function invoiceForPaymentIntent(string $paymentIntentId): ?string
    {
        $page = Cashier::stripe()->invoicePayments->all([
            'payment' => ['type' => 'payment_intent', 'payment_intent' => $paymentIntentId],
            'limit'   => 1,
        ]);

        return $page->data[0]->invoice ?? null;
    }

    /**
     * Stop Stripe retrying an invoice on its own. Used for a failed
     * add-employees charge: the change it pays for is discarded when Stripe's
     * pending update expires, so a retry days later would take the money and
     * add nobody. The hosted page stays payable while the change is pending.
     */
    public function stopAutomaticRetries(string $invoiceId): void
    {
        Cashier::stripe()->invoices->update($invoiceId, ['auto_advance' => false]);
    }

    /** Void $invoiceId if it is still open. True when it was voided. */
    public function voidIfOpen(string $invoiceId): bool
    {
        $stripe = Cashier::stripe();

        if ($stripe->invoices->retrieve($invoiceId)->status !== 'open') {
            return false;
        }

        $stripe->invoices->voidInvoice($invoiceId);

        return true;
    }

    /**
     * Invoices created since $since (unix time), newest first, as arrays —
     * for the backfill and the daily reconcile.
     *
     * @return iterable<int, array<string, mixed>>
     */
    public function invoicesSince(int $since): iterable
    {
        $page = Cashier::stripe()->invoices->all([
            'created' => ['gte' => $since],
            'limit'   => 100,
            'expand'  => ['data.payments'],
        ]);

        foreach ($page->autoPagingIterator() as $invoice) {
            yield $invoice->toArray();
        }
    }
}
