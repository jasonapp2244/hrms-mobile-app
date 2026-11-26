<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\CompanyPayment;
use App\Services\PaymentRecorder;
use App\Services\StripeGateway;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Laravel\Cashier\Cashier;

/**
 * Copy Stripe's invoices into the payments log.
 *
 * `emp:payments-import` once, on the first install of payment tracking, so
 * the history is not empty for companies that already paid.
 * `emp:payments-reconcile` (a subclass, last 7 days) every day: the net under
 * a webhook Stripe could not deliver. Both write through PaymentRecorder,
 * keyed on the invoice id, so running either any number of times adds each
 * invoice once.
 */
class ImportPayments extends Command
{
    protected $signature = 'emp:payments-import {--days=3650 : How far back to read Stripe invoices}';

    protected $description = 'Copy Stripe invoices into the platform payments log (safe to repeat)';

    public function handle(StripeGateway $stripe, PaymentRecorder $recorder): int
    {
        if (! filled(config('cashier.secret'))) {
            $this->warn('Stripe is not configured (STRIPE_SECRET). Nothing to read.');

            return self::SUCCESS;
        }

        $since = now()->subDays(max(1, (int) $this->option('days')))->timestamp;
        $added = 0;
        $updated = 0;

        try {
            foreach ($stripe->invoicesSince($since) as $invoice) {
                $status = $this->statusOf($invoice);
                $company = $status ? Cashier::findBillable($invoice['customer'] ?? null) : null;

                if (! $company instanceof Company || ! $this->isSubscriptionInvoice($invoice)) {
                    continue;
                }

                $before = CompanyPayment::where('stripe_invoice_id', $invoice['id'])->value('status');

                if ($before === $status) {
                    continue;
                }

                $recorder->fromInvoice($company, $invoice, $status);
                $before === null ? $added++ : $updated++;
                $this->line("  {$status}  {$company->name}  {$invoice['id']}");
            }
        } catch (\Stripe\Exception\ApiErrorException $e) {
            report($e);
            $this->error('Stripe could not be read: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->info("{$added} payment(s) added, {$updated} updated.");

        if ($added + $updated > 0 && $this->isReconcile()) {
            // A webhook was missed: worth a look at why (endpoint, secret).
            Log::warning("Payments reconcile found {$added} missing and {$updated} out-of-date payment(s) — check the Stripe webhook endpoint.");
        }

        return self::SUCCESS;
    }

    protected function isReconcile(): bool
    {
        return false;
    }

    /** paid | failed, or null for drafts, voided and not-yet-attempted invoices. */
    private function statusOf(array $invoice): ?string
    {
        return match ($invoice['status'] ?? null) {
            'paid'          => CompanyPayment::STATUS_PAID,
            'uncollectible' => CompanyPayment::STATUS_FAILED,
            'open'          => ((int) ($invoice['attempt_count'] ?? 0)) > 0 ? CompanyPayment::STATUS_FAILED : null,
            default         => null,
        };
    }

    private function isSubscriptionInvoice(array $invoice): bool
    {
        return ! empty($invoice['subscription'])
            || ! empty($invoice['parent']['subscription_details']['subscription'] ?? null)
            || in_array($invoice['billing_reason'] ?? '', ['subscription_create', 'subscription_cycle', 'subscription_update'], true);
    }
}
