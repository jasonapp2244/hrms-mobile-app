<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Plan;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Cashier\Subscription;

/**
 * The switch from Stripe test keys to live keys.
 *
 * Stripe's test and live modes share nothing: a price, customer or
 * subscription made with test keys does not exist for live keys, and a
 * checkout naming one fails with "No such price". KEMP keeps the Stripe
 * prices it made (plans.stripe_price_id, companies.custom_stripe_price_id),
 * so after the keys change those ids must be forgotten; the next purchase
 * then makes a live price (App\Services\PlanPricing), exactly as on a fresh
 * install. Plans, prices in cents, deals and seats are untouched.
 *
 * --customers also forgets the test-mode Stripe customers and Cashier's
 * subscription rows, for a server where test payments were made on the same
 * database. Company status and "paid until" are never changed: the companies
 * concerned are listed so the platform owner decides what they are owed.
 */
class ResetStripeTestIds extends Command
{
    protected $signature = 'emp:stripe-reset-test-ids
                            {--customers : Also forget test-mode Stripe customers and subscriptions}
                            {--dry-run : Show what would change, change nothing}
                            {--force : Do not ask for confirmation}';

    protected $description = 'Forget the Stripe test-mode price ids (and optionally customers) when switching to live keys';

    public function handle(): int
    {
        $plans = Plan::whereNotNull('stripe_price_id')->get(['id', 'name', 'stripe_price_id']);
        $deals = Company::whereNotNull('custom_stripe_price_id')->get(['id', 'name', 'custom_stripe_price_id']);
        $withCustomers = $this->option('customers');
        $customers = $withCustomers
            ? Company::whereNotNull('stripe_id')->get(['id', 'name', 'status', 'paid_until', 'stripe_id'])
            : collect();
        $subscriptions = $withCustomers ? Subscription::whereIn('company_id', $customers->pluck('id'))->count() : 0;

        $this->line("Plan prices to forget:  {$plans->count()}");
        foreach ($plans as $plan) {
            $this->line("  {$plan->name}  {$plan->stripe_price_id}");
        }
        $this->line("Custom deal prices:     {$deals->count()}");
        foreach ($deals as $company) {
            $this->line("  {$company->name}  {$company->custom_stripe_price_id}");
        }

        if ($withCustomers) {
            $this->line("Stripe customers:       {$customers->count()} (with {$subscriptions} subscription row(s))");
            foreach ($customers as $company) {
                $until = $company->paid_until?->toDateString() ?? '-';
                $this->line("  {$company->name}  {$company->status}  paid until {$until}");
            }
        }

        if ($plans->isEmpty() && $deals->isEmpty() && $customers->isEmpty()) {
            $this->info('Nothing to reset.');

            return self::SUCCESS;
        }

        if (str_starts_with((string) config('cashier.secret'), 'sk_test_')) {
            $this->warn('STRIPE_SECRET is still a test key: new prices will be made in test mode again. Switch to the live keys first if you are going live.');
        }

        if ($this->option('dry-run')) {
            $this->info('Dry run: nothing changed.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Forget these Stripe ids?', false)) {
            $this->warn('Cancelled: nothing changed.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($plans, $deals, $customers) {
            Plan::whereKey($plans->pluck('id'))->update(['stripe_price_id' => null]);
            Company::whereKey($deals->pluck('id'))->update(['custom_stripe_price_id' => null]);

            if ($customers->isNotEmpty()) {
                $ids = $customers->pluck('id');
                $subs = Subscription::whereIn('company_id', $ids)->pluck('id');
                DB::table('subscription_items')->whereIn('subscription_id', $subs)->delete();
                Subscription::whereKey($subs)->delete();
                Company::whereKey($ids)->update(['stripe_id' => null, 'pm_type' => null, 'pm_last_four' => null]);
            }
        });

        Log::notice('Stripe test ids reset', [
            'plans' => $plans->count(), 'deals' => $deals->count(), 'customers' => $customers->count(),
        ]);

        $this->info("Done: {$plans->count()} plan price(s) and {$deals->count()} deal price(s) forgotten"
            . ($withCustomers ? ", {$customers->count()} customer(s) and {$subscriptions} subscription(s) removed" : '') . '.');
        $this->line('The next purchase creates the Stripe prices again under the current keys.');

        if ($customers->isNotEmpty()) {
            $this->warn('Company status and "paid until" were not changed. Review the companies listed above in /platform/companies.');
        }

        return self::SUCCESS;
    }
}
