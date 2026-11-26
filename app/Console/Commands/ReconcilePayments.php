<?php

namespace App\Console\Commands;

/**
 * The daily check that the payments log has every Stripe invoice of the last
 * week — anything a lost webhook missed is added. See ImportPayments.
 */
class ReconcilePayments extends ImportPayments
{
    protected $signature = 'emp:payments-reconcile {--days=7 : How many days back to check}';

    protected $description = 'Add any Stripe invoice of the last few days missing from the payments log';

    protected function isReconcile(): bool
    {
        return true;
    }
}
