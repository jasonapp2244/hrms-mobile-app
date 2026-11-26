<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Plan;

/**
 * The Stripe price behind a plan, or behind one company's custom deal.
 *
 * Prices are created the first time somebody buys, not when the plan is
 * saved: the platform owner can edit plans on a server that has no Stripe keys
 * yet, and a Stripe outage never leaves a plan half-saved. When a price
 * changes, the old Stripe price is archived (best effort) and forgotten; the
 * next purchase makes a new one. Companies already paying keep the price they
 * bought at until they change plan — their next renewal bills the same.
 *
 * Each Stripe price carries `plan_id` (and `company_id` for a deal) in its
 * metadata, which is how the webhook knows what a subscription is on.
 */
class PlanPricing
{
    public function __construct(private StripeGateway $stripe) {}

    /**
     * The Stripe price a new purchase by $company should use: its custom
     * deal's price when it has one (with or without a plan), else $plan's.
     */
    public function priceIdFor(Company $company, ?Plan $plan): string
    {
        if ($company->custom_price_cents !== null) {
            if (! $company->custom_stripe_price_id) {
                $id = $this->stripe->createYearlyPrice(
                    $company->custom_price_cents,
                    $plan?->currency ?? 'USD',
                    config('app.name') . ' — ' . $company->name . ' (custom)',
                    array_filter(['plan_id' => $plan?->id, 'company_id' => $company->id]),
                );
                $company->forceFill(['custom_stripe_price_id' => $id])->save();
            }

            return $company->custom_stripe_price_id;
        }

        if ($plan === null) {
            throw new \RuntimeException('Choose a plan first.');
        }

        if (! $plan->stripe_price_id) {
            $id = $this->stripe->createYearlyPrice(
                $plan->price_cents,
                $plan->currency,
                config('app.name') . ' — ' . $plan->name,
                ['plan_id' => $plan->id],
            );
            $plan->forceFill(['stripe_price_id' => $id])->save();
        }

        return $plan->stripe_price_id;
    }

    /** A plan's price changed: retire its Stripe price so the next sale makes a new one. */
    public function planRepriced(Plan $plan): void
    {
        $old = $plan->stripe_price_id;
        $plan->forceFill(['stripe_price_id' => null])->save();
        $this->archiveQuietly($old);
    }

    /** A company's custom price changed or was removed. */
    public function dealRepriced(Company $company): void
    {
        $old = $company->custom_stripe_price_id;
        $company->forceFill(['custom_stripe_price_id' => null])->save();
        $this->archiveQuietly($old);
    }

    /**
     * Archiving only stops the old price being sold, which nothing here does
     * any more anyway — so a failure is reported, never shown as an error.
     */
    private function archiveQuietly(?string $priceId): void
    {
        if (! $priceId || ! filled(config('cashier.secret'))) {
            return;
        }

        try {
            $this->stripe->archivePrice($priceId);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
