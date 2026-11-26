<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\User;
use App\Services\CompanyAccess;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The daily pass over every company's subscription status.
 *
 * Stripe's webhooks move a company the moment something happens — paid,
 * failed, cancelled. This is the clock for the things that happen because
 * nothing did: a grace week running out, a complimentary period ending, a
 * sign-up that never paid. Every status change goes through CompanyAccess.
 *
 * Safe to run any number of times a day; each rule only matches companies
 * that are not yet where it would put them.
 */
class BillingSweep extends Command
{
    protected $signature = 'emp:billing-sweep {--dry-run : Report what would change and change nothing}';

    protected $description = 'Suspend lapsed companies and clear sign-ups that never paid';

    /** Days of grace after a failed renewal before the company is held. */
    public const GRACE_DAYS = 7;   // keep in step with config('billing.grace_days')

    /** Days an unpaid sign-up is kept before it is removed. */
    public const UNPAID_SIGNUP_DAYS = 7;

    public function handle(CompanyAccess $access): int
    {
        $dry = (bool) $this->option('dry-run');
        $changes = 0;

        // 1. The grace week after a failed renewal is over.
        Company::where('status', Company::STATUS_PAST_DUE)
            ->where('past_due_since', '<=', now()->subDays(self::GRACE_DAYS))
            ->each(function (Company $c) use ($access, $dry, &$changes) {
                $this->line("  suspend  #{$c->id} {$c->name} — renewal unpaid for " . self::GRACE_DAYS . ' days');
                $dry || $access->suspend($c, 'Renewal not paid within ' . self::GRACE_DAYS . ' days');
                $changes++;
            });

        // 2. A complimentary period with an end date has ended. No end date
        //    (the store-review demo company) never matches.
        Company::where('status', Company::STATUS_ACTIVE)
            ->where('billing_mode', Company::BILLING_COMPLIMENTARY)
            ->whereNotNull('paid_until')
            ->where('paid_until', '<', now())
            ->each(function (Company $c) use ($access, $dry, &$changes) {
                $this->line("  suspend  #{$c->id} {$c->name} — complimentary period ended");
                $dry || $access->suspend($c, 'Complimentary period ended');
                $changes++;
            });

        // 3. A Stripe company whose paid year ran out with no word from Stripe.
        //    Normally the renewal webhook arrives first and this never matches;
        //    it is the net under a lost webhook, which would otherwise mean a
        //    year of free access nobody notices.
        Company::where('status', Company::STATUS_ACTIVE)
            ->where('billing_mode', Company::BILLING_STRIPE)
            ->whereNotNull('paid_until')
            ->where('paid_until', '<', now()->subDay())
            ->each(function (Company $c) use ($access, $dry, &$changes) {
                $this->line("  past due #{$c->id} {$c->name} — paid year ended without a renewal");
                $dry || $access->markPastDue($c);
                $changes++;
            });

        // 4. Sign-ups that never paid. They hold nothing but the owner's login
        //    and the defaults the sign-up created, so removing them loses no
        //    customer data — and keeps the email free for a fresh attempt.
        Company::where('status', Company::STATUS_PENDING)
            ->where('created_at', '<=', now()->subDays(self::UNPAID_SIGNUP_DAYS))
            ->each(function (Company $c) use ($dry, &$changes) {
                $this->line("  remove   #{$c->id} {$c->name} — signed up, never paid");

                if (! $dry) {
                    DB::transaction(function () use ($c) {
                        User::where('company_id', $c->id)->delete();
                        $c->delete();
                    });
                }

                $changes++;
            });

        // 5. A cancelled company's data, kept `purge_after_days` after the
        //    subscription ended, then deleted for good. Warned twice first.
        $purgeAfter = (int) config('billing.purge_after_days', 90);

        Company::where('status', Company::STATUS_CANCELLED)
            ->whereNotNull('cancelled_at')
            ->where('cancelled_at', '<=', now()->subDays($purgeAfter))
            ->each(function (Company $c) use ($dry, &$changes, $purgeAfter) {
                $this->line("  PURGE    #{$c->id} {$c->name} — cancelled {$purgeAfter}+ days ago");

                if (! $dry) {
                    [$id, $name, $owner] = [$c->id, $c->name, $c->owner?->email];
                    app(\App\Services\CompanyPurger::class)->purge($c);
                    app(\App\Services\BillingNotifier::class)->purged($id, $name, $owner);
                }

                $changes++;
            });

        // 6. Reminders. Each is sent once: the cache key names the company,
        //    the kind and the date it is about, and the sweep runs hourly.
        if (! $dry) {
            $this->renewalReminders();
            $this->unpaidReminders();
            $this->deletionWarnings();
        }

        $this->info($changes === 0
            ? '  Nothing to change.'
            : "  {$changes} compan" . ($changes === 1 ? 'y' : 'ies') . ($dry ? ' would change (dry run).' : ' changed.'));

        return self::SUCCESS;
    }

    /** 30 and 7 days before a Stripe company's yearly renewal. */
    private function renewalReminders(): void
    {
        foreach ((array) config('billing.renewal_reminders', [30, 7]) as $days) {
            $day = now()->addDays((int) $days);

            Company::where('status', Company::STATUS_ACTIVE)
                ->where('billing_mode', Company::BILLING_STRIPE)
                ->whereBetween('paid_until', [$day->copy()->startOfDay(), $day->copy()->endOfDay()])
                ->each(fn (Company $c) => $this->remindOnce($c, 'renewal', $c->paid_until->toDateString() . ":{$days}"));
        }
    }

    /** One and three days after a sign-up that has not paid. */
    private function unpaidReminders(): void
    {
        foreach ([1, 3] as $days) {
            $day = now()->subDays($days);

            Company::where('status', Company::STATUS_PENDING)
                ->whereBetween('created_at', [$day->copy()->startOfDay(), $day->copy()->endOfDay()])
                ->each(fn (Company $c) => $this->remindOnce($c, 'unpaid', (string) $days));
        }
    }

    /** On each warning day, to the owner and every admin of a cancelled company. */
    private function deletionWarnings(): void
    {
        $purgeAfter = (int) config('billing.purge_after_days', 90);

        foreach ((array) config('billing.purge_warnings', [60, 83]) as $days) {
            $day = now()->subDays((int) $days);

            Company::where('status', Company::STATUS_CANCELLED)
                ->whereBetween('cancelled_at', [$day->copy()->startOfDay(), $day->copy()->endOfDay()])
                ->each(function (Company $c) use ($days, $purgeAfter) {
                    if (! \Illuminate\Support\Facades\Cache::add("billing:purge-warning:{$c->id}:{$days}", true, now()->addDays($purgeAfter))) {
                        return;
                    }

                    $deleteOn = $c->cancelled_at->copy()->addDays($purgeAfter)->timezone($c->tz())->format('M j, Y');

                    User::where('company_id', $c->id)->get()
                        ->filter(fn (User $u) => $u->id === $c->owner_user_id || $u->hasRole('admin'))
                        ->each(fn (User $u) => $u->notify(new \App\Notifications\DataDeletionWarning($c, $deleteOn)));

                    $this->line("  warn     #{$c->id} {$c->name} — data deleted on {$deleteOn}");
                });
        }
    }

    private function remindOnce(Company $company, string $kind, string $about): void
    {
        if (! $company->owner) {
            return;
        }

        if (\Illuminate\Support\Facades\Cache::add("billing:reminder:{$company->id}:{$kind}:{$about}", true, now()->addDays(40))) {
            $company->owner->notify(new \App\Notifications\BillingReminder($company, $kind));
            $this->line("  remind   #{$company->id} {$company->name} — {$kind}");
        }
    }
}
