<?php

namespace App\Services;

use App\Models\Company;
use App\Models\CompanyPayment;
use App\Models\Plan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Turns a Stripe invoice into the one CompanyPayment row the platform owner
 * sees. Used by the webhook, the backfill and the daily reconcile, so all
 * three write identical rows — and, keyed on the invoice id, never two.
 *
 * Reads both invoice shapes Stripe has used: the older top-level
 * `subscription` / `charge` / line `price`, and the current
 * `parent.subscription_details` / `payments` / line `pricing.price_details`.
 */
class PaymentRecorder
{
    public function __construct(private StripeGateway $stripe) {}

    /** Record (or update) the payment for $invoice. $status: paid | failed. */
    public function fromInvoice(Company $company, array $invoice, string $status): ?CompanyPayment
    {
        $id = $invoice['id'] ?? null;

        if ($id === null) {
            return null;
        }

        $existing = CompanyPayment::where('stripe_invoice_id', $id)->first();

        // A paid (or refunded) invoice is final: a late "failed" event for it changes nothing.
        if ($existing?->isSettled() && $status === CompanyPayment::STATUS_FAILED) {
            return $existing;
        }

        [$before, $after, $priceBefore, $priceAfter, $start, $end] = $this->lines($invoice);
        $plan = $this->planFor($company, $priceAfter);
        $charge = $this->charge($invoice);

        // A paid invoice on the current API names no PaymentIntent, and a
        // refund can only be matched through it — so ask Stripe once.
        if ($status === CompanyPayment::STATUS_PAID && $charge['charge'] === null && $charge['payment_intent'] === null
            && $existing?->stripe_payment_intent === null) {
            $charge['payment_intent'] = $this->ask(fn () => $this->stripe->paymentIntentForInvoice($id), "payment intent for {$id}");
        }

        $row = $existing ?? new CompanyPayment(['stripe_invoice_id' => $id]);
        $row->fill([
            'company_id'            => $company->id,
            'company_name'          => $company->name,
            'plan_id'               => $plan?->id,
            'plan_name'             => $plan?->name ?? ($company->hasCustomDeal() ? 'Custom plan' : null),
            'type'                  => $this->type($invoice, $existing, $priceBefore, $priceAfter),
            'status'                => $status,
            'amount_cents'          => (int) ($status === CompanyPayment::STATUS_PAID
                ? ($invoice['amount_paid'] ?? $invoice['total'] ?? 0)
                : ($invoice['amount_due'] ?? $invoice['total'] ?? 0)),
            'currency'              => strtoupper((string) ($invoice['currency'] ?? 'usd')),
            'seats_before'          => $before,
            'seats_after'           => $after,
            'period_start'          => $start,
            'period_end'            => $end,
            'stripe_charge_id'      => $charge['charge'] ?? $row->stripe_charge_id,
            'stripe_payment_intent' => $charge['payment_intent'] ?? $row->stripe_payment_intent,
            'invoice_url'           => $invoice['hosted_invoice_url'] ?? $row->invoice_url,
            'invoice_pdf'           => $invoice['invoice_pdf'] ?? $row->invoice_pdf,
            'failure_reason'        => $status === CompanyPayment::STATUS_FAILED ? $this->failureReason($invoice) : null,
            'occurred_at'           => $this->when($invoice, $status),
        ]);
        $row->save();

        return $row;
    }

    /**
     * A later word from Stripe on an unpaid invoice: the bank wants the
     * customer to confirm it (action_required), or Stripe voided it (void).
     * Never touches a paid or refunded row, and never creates one — the
     * "failed" event that comes first has already written it.
     */
    public function markUnpaid(array $invoice, string $status, string $reason): ?CompanyPayment
    {
        $row = CompanyPayment::where('stripe_invoice_id', $invoice['id'] ?? '__none__')->first();

        if ($row === null || $row->isSettled()) {
            return $row;
        }

        $row->forceFill(['status' => $status, 'failure_reason' => $reason])->save();

        return $row;
    }

    /**
     * A refund on a charge: the payment it belongs to is marked refunded
     * (fully) or keeps "paid" with the refunded part recorded (partly).
     */
    public function refund(array $charge): ?CompanyPayment
    {
        $row = CompanyPayment::query()
            ->where(function ($q) use ($charge) {
                $q->where('stripe_charge_id', $charge['id'] ?? '__none__');
                if (! empty($charge['payment_intent'])) {
                    $q->orWhere('stripe_payment_intent', $charge['payment_intent']);
                }
                if (! empty($charge['invoice'])) {
                    $q->orWhere('stripe_invoice_id', $charge['invoice']);
                }
            })
            ->first();

        // The current API puts no invoice on a charge: find it from the
        // PaymentIntent (rows written before the id was stored, too).
        if ($row === null && ! empty($charge['payment_intent'])) {
            $pi = $this->idOf($charge['payment_intent']);
            $invoiceId = $pi ? $this->ask(fn () => $this->stripe->invoiceForPaymentIntent($pi), "invoice for {$pi}") : null;
            $row = $invoiceId ? CompanyPayment::where('stripe_invoice_id', $invoiceId)->first() : null;
            $row?->forceFill(['stripe_payment_intent' => $pi, 'stripe_charge_id' => $charge['id'] ?? $row->stripe_charge_id]);
        }

        if ($row === null) {
            return null;
        }

        $refunded = (int) ($charge['amount_refunded'] ?? 0);
        $row->forceFill([
            'refunded_cents' => $refunded,
            'status'         => $refunded >= $row->amount_cents ? CompanyPayment::STATUS_REFUNDED : $row->status,
        ])->save();

        return $row;
    }

    /**
     * Seats before/after and prices before/after, from the invoice lines.
     * A proration invoice has a credit line (old quantity, negative) and a
     * charge line (new quantity); every other invoice has one line.
     *
     * @return array{0: ?int, 1: ?int, 2: ?string, 3: ?string, 4: ?Carbon, 5: ?Carbon}
     */
    private function lines(array $invoice): array
    {
        $lines = $invoice['lines']['data'] ?? [];
        $credit = null;
        $charge = null;

        foreach ($lines as $line) {
            if ((int) ($line['amount'] ?? 0) < 0) {
                $credit ??= $line;
            } else {
                $charge = $line;
            }
        }

        $charge ??= $lines[0] ?? null;
        $after = isset($charge['quantity']) ? (int) $charge['quantity'] : null;
        $before = $credit !== null && isset($credit['quantity']) ? (int) $credit['quantity'] : null;

        $start = $charge['period']['start'] ?? $invoice['period_start'] ?? null;
        $end = $charge['period']['end'] ?? $invoice['period_end'] ?? null;

        return [
            $before,
            $after,
            $credit ? $this->linePrice($credit) : null,
            $charge ? $this->linePrice($charge) : null,
            $start ? Carbon::createFromTimestamp((int) $start) : null,
            $end ? Carbon::createFromTimestamp((int) $end) : null,
        ];
    }

    private function linePrice(array $line): ?string
    {
        $price = $line['price'] ?? null;

        return is_array($price) ? ($price['id'] ?? null)
            : ($price ?? ($line['pricing']['price_details']['price'] ?? null));
    }

    private function type(array $invoice, ?CompanyPayment $existing, ?string $priceBefore, ?string $priceAfter): string
    {
        $reason = $invoice['billing_reason'] ?? '';

        if ($reason === 'subscription_create') {
            return CompanyPayment::TYPE_FIRST;
        }

        if ($reason === 'subscription_update') {
            return $priceBefore !== null && $priceAfter !== null && $priceBefore !== $priceAfter
                ? CompanyPayment::TYPE_PLAN
                : CompanyPayment::TYPE_SEATS;
        }

        // A renewal that failed first and was paid later is a "pay now".
        if ($existing?->status === CompanyPayment::STATUS_FAILED || (int) ($invoice['attempt_count'] ?? 1) > 1) {
            return CompanyPayment::TYPE_PAY_NOW;
        }

        return CompanyPayment::TYPE_RENEWAL;
    }

    /** The plan behind a Stripe price; the company's own plan if it is not a known one. */
    private function planFor(Company $company, ?string $priceId): ?Plan
    {
        if ($priceId !== null && ($plan = Plan::where('stripe_price_id', $priceId)->first())) {
            return $plan;
        }

        return $company->plan;
    }

    /** @return array{charge: ?string, payment_intent: ?string} */
    private function charge(array $invoice): array
    {
        $payment = $invoice['payments']['data'][0]['payment'] ?? [];

        return [
            'charge'         => $this->idOf($invoice['charge'] ?? null) ?? $this->idOf($payment['charge'] ?? null),
            'payment_intent' => $this->idOf($invoice['payment_intent'] ?? null) ?? $this->idOf($payment['payment_intent'] ?? null),
        ];
    }

    /**
     * A Stripe lookup that must never stop a webhook: on failure the row is
     * still written, just without the id, and the error is logged.
     *
     * @param  callable(): ?string  $lookup
     */
    private function ask(callable $lookup, string $what): ?string
    {
        try {
            return $lookup();
        } catch (\Throwable $e) {
            Log::warning("Stripe lookup failed: {$what}", ['error' => $e->getMessage()]);

            return null;
        }
    }

    private function idOf(mixed $value): ?string
    {
        return is_array($value) ? ($value['id'] ?? null) : (is_string($value) && $value !== '' ? $value : null);
    }

    private function failureReason(array $invoice): string
    {
        $attempt = (int) ($invoice['attempt_count'] ?? 1);
        $why = $invoice['last_finalization_error']['message'] ?? 'The card was declined or there is no card on file';

        return mb_substr("{$why} (attempt {$attempt})", 0, 500);
    }

    private function when(array $invoice, string $status): Carbon
    {
        $at = $status === CompanyPayment::STATUS_PAID
            ? ($invoice['status_transitions']['paid_at'] ?? null)
            : null;

        $at ??= $invoice['created'] ?? null;

        return $at ? Carbon::createFromTimestamp((int) $at) : now();
    }
}
