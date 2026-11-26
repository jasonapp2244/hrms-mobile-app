<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Company;
use Illuminate\Support\Carbon;

/**
 * The only code that changes a company's subscription status.
 *
 * `companies.status` is what every access check reads — the web middleware,
 * the API middleware, the scheduled commands. If the Stripe webhook, the
 * platform owner's panel and the daily sweep each wrote that column their own
 * way, sooner or later two of them would disagree about what "paid" means and
 * a paying customer would be locked out (or an unpaid one let in) with no
 * single place to look. So they all come through here, and every change is
 * written to the activity log with the reason.
 */
class CompanyAccess
{
    /** Paid: Stripe confirmed an invoice, or the platform owner granted it. */
    public function markPaid(Company $company, ?Carbon $paidUntil, string $mode = Company::BILLING_STRIPE, array $details = []): void
    {
        $this->transition($company, Company::STATUS_ACTIVE, [
            'billing_mode'     => $mode,
            'paid_until'       => $paidUntil,
            'past_due_since'   => null,
            'suspended_reason' => null,
            // Paying again before the purge cancels it.
            'cancelled_at'     => null,
        ], $mode === Company::BILLING_COMPLIMENTARY ? 'Complimentary access granted' : 'Payment received',
            $mode === Company::BILLING_COMPLIMENTARY ? 'complimentary' : 'paid', $details);
    }

    /** Free access by the platform owner. No `$until` = never expires. */
    public function grantComplimentary(Company $company, ?Carbon $until = null): void
    {
        $this->markPaid($company, $until, Company::BILLING_COMPLIMENTARY);
    }

    /**
     * A renewal failed. Still allowed in: the grace period is the point.
     *
     * Only from active — a suspended or cancelled company does not become
     * "past due" again because Stripe retried a card, which would quietly let
     * them back in.
     */
    public function markPastDue(Company $company): void
    {
        if ($company->status !== Company::STATUS_ACTIVE) {
            return;
        }

        $this->transition($company, Company::STATUS_PAST_DUE, [
            'past_due_since' => now(),
        ], 'Renewal payment failed', 'past_due');
    }

    public function suspend(Company $company, string $reason): void
    {
        $this->transition($company, Company::STATUS_SUSPENDED, [
            'suspended_reason' => $reason,
        ], 'Suspended: ' . $reason, 'suspended');
    }

    /** The subscription has ended — the admin cancelled and the paid year ran out. */
    public function cancel(Company $company): void
    {
        $this->transition($company, Company::STATUS_CANCELLED, [
            'cancelled_at' => now(),
        ], 'Subscription ended', 'cancelled');
    }

    /** The platform owner lifts a suspension without a new payment. */
    public function reactivate(Company $company): void
    {
        $this->transition($company, Company::STATUS_ACTIVE, [
            'past_due_since'   => null,
            'suspended_reason' => null,
            'cancelled_at'     => null,
        ], 'Reactivated by the platform owner', 'reactivated');
    }

    private function transition(Company $company, string $status, array $extra, string $why, string $event, array $details = []): void
    {
        $from = $company->status;

        $company->forceFill($extra + [
            'status'            => $status,
            'status_changed_at' => now(),
        ])->save();

        ActivityLog::record(
            event: ActivityLog::COMPANY_STATUS_CHANGED,
            description: "{$why} ({$from} → {$status})",
            subject: $company,
            companyId: $company->id,
        );

        // Both sides hear about it: the customer's admins and the platform owner.
        app(BillingNotifier::class)->statusChanged($company, $event, $from, $details);
    }
}
