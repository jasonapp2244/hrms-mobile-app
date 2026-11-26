<?php

namespace App\Services;

use App\Models\Company;
use App\Models\CompanyPayment;
use App\Models\Plan;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Everything KEMP asks Stripe, in one place.
 *
 * What a company buys: a yearly plan (Tier 1/2/3, edited by the platform
 * owner) for a number of employees — "seats". Price = seats × the plan's
 * yearly per-employee price. The plan's limit caps the seats; a deal the
 * platform owner made for one company overrides the price and/or the limit.
 *
 * The buttons, never overlapping:
 *
 *  - **Subscribe** — no live subscription (a new sign-up, a company that
 *    cancelled, a complimentary period that ended): Stripe Checkout for the
 *    chosen plan and seats.
 *  - **Add employees / change plan** — a live, paid-up subscription: one
 *    payment now for the rest of the paid year (Stripe's proration), and the
 *    seat limit rises as soon as it is paid. Fewer employees costs nothing
 *    now and bills less at renewal.
 *  - **Pay now** — a live subscription whose renewal failed: the open
 *    invoice's own Stripe-hosted payment page.
 *  - **Manage** — card, invoices, cancel: the Stripe Customer Portal.
 *
 * None of these decide that a company is paid. That is Stripe's webhook
 * (App\Listeners\SyncCompanyFromStripe) through CompanyAccess, never a
 * browser coming back to a success URL.
 */
class Billing
{
    public const ACTION_SUBSCRIBE = 'subscribe';
    public const ACTION_PAY       = 'pay';
    public const ACTION_MANAGE    = 'manage';
    public const ACTION_NONE      = 'none';

    public function __construct(
        private PlanPricing $pricing,
        private StripeGateway $stripe,
    ) {}

    public function configured(): bool
    {
        return filled(config('cashier.secret')) && Plan::active()->exists();
    }

    /** Which button this company should see. */
    public function action(Company $company): string
    {
        $subscription = $this->liveSubscription($company);

        if ($subscription === null) {
            // A complimentary company with no end date has nothing to pay.
            if ($company->isComplimentary() && $company->allowsAccess() && $company->paid_until === null) {
                return self::ACTION_NONE;
            }

            return self::ACTION_SUBSCRIBE;
        }

        return in_array($subscription->stripe_status, ['past_due', 'unpaid', 'incomplete'], true)
            ? self::ACTION_PAY
            : self::ACTION_MANAGE;
    }

    /**
     * The subscription that still counts, if any: not ended.
     * A cancelled one still inside its paid year counts until that year ends.
     */
    public function liveSubscription(Company $company): ?\Laravel\Cashier\Subscription
    {
        $subscription = $company->subscription(config('billing.subscription'));

        if ($subscription === null || $subscription->ended() || $subscription->stripe_status === 'incomplete_expired') {
            return null;
        }

        return $subscription;
    }

    /**
     * The plans this company may buy: its custom deal's one option when it
     * has a deal, else every active plan.
     *
     * @return list<array<string, mixed>>
     */
    public function plansFor(Company $company): array
    {
        if ($company->hasCustomDeal()) {
            $plan = $company->plan;

            return [[
                'id'            => $plan?->id,
                'name'          => $plan?->name ?? 'Custom plan',
                'price_cents'   => $company->ratePriceCents(),
                'currency'      => $plan?->currency ?? 'USD',
                'max_employees' => $company->maxEmployees(),
                'display'       => $company->ratePriceCents() !== null ? Plan::money($company->ratePriceCents(), $plan?->currency ?? 'USD') : null,
                'custom'        => true,
            ]];
        }

        return Plan::active()->get()->map(fn (Plan $p) => $p->toBillingArray() + ['custom' => false])->values()->all();
    }

    /**
     * A Stripe Checkout URL for a new yearly subscription: $seats employees
     * on $plan.
     *
     * One open session per company and choice, reused for half an hour: two
     * taps, or the owner on two phones, open the same page and pay once.
     */
    public function checkoutUrl(Company $company, ?Plan $plan, int $seats, string $successUrl, string $cancelUrl): string
    {
        $this->assertConfigured();

        if ($this->liveSubscription($company) !== null) {
            throw new RuntimeException('This company already has a subscription.');
        }

        [$plan, $max] = $this->resolvePlan($company, $plan);
        $this->assertSeats($company, $seats, $max);

        $priceId = $this->pricing->priceIdFor($company, $plan);
        $signature = "{$priceId}:{$seats}";

        $cached = Cache::get("billing:checkout:{$company->id}");
        if (is_array($cached) && ($cached['sig'] ?? null) === $signature) {
            return $cached['url'];
        }

        $company->createOrGetStripeCustomer([
            'metadata' => ['company_id' => (string) $company->id],
        ]);

        $url = $company
            ->newSubscription(config('billing.subscription'), $priceId)
            ->quantity($seats, $priceId)
            ->withMetadata(['company_id' => (string) $company->id])
            ->checkout([
                'success_url'         => $successUrl,
                'cancel_url'          => $cancelUrl,
                'client_reference_id' => (string) $company->id,
                // Plans are sold in USD. Adaptive Pricing would show the price
                // converted to the visitor's local currency (seen: PKR on a
                // phone abroad) and bill in it; KEMP's receipts, payments log
                // and revenue figures are all USD.
                'adaptive_pricing'    => ['enabled' => false],
            ])->url;

        Cache::put("billing:checkout:{$company->id}", ['sig' => $signature, 'url' => $url], now()->addMinutes(30));

        return $url;
    }

    /** Forget the reusable Checkout session — once it is paid, or it failed. */
    public function forgetCheckout(Company $company): void
    {
        Cache::forget("billing:checkout:{$company->id}");
    }

    /**
     * What going to $seats employees (on $plan, or the current plan) would
     * charge today, for the confirm step. Stripe's own proration, so the
     * number shown is the number charged.
     *
     * @return array{amount_cents: int, display: string, seats: int, plan_id: ?int, yearly_display: ?string}
     */
    public function previewChange(Company $company, int $seats, ?Plan $plan = null): array
    {
        [$subscription, $item, $plan, $priceId, $max] = $this->changeContext($company, $plan);
        $this->assertSeats($company, $seats, $max);

        $cents = $this->stripe->previewChange($company->stripe_id, $subscription->stripe_id, $item->stripe_id, $priceId, $seats);
        $currency = $plan?->currency ?? 'USD';
        $rate = $this->rateForPrice($company, $priceId, $plan);

        return [
            'amount_cents'   => $cents,
            'display'        => Plan::money(max(0, $cents), $currency),
            'seats'          => $seats,
            'plan_id'        => $plan?->id,
            'yearly_display' => $rate !== null ? Plan::money($rate * $seats, $currency) . ' / year' : null,
        ];
    }

    /**
     * Change the number of employees (and, optionally, the plan) of a live,
     * paid-up subscription.
     *
     * More employees or a different plan: charged now, applied once paid.
     * Fewer on the same plan: applied now, nothing charged, the next renewal
     * bills less. Either way the company keeps its renewal date.
     *
     * @return array{paid: bool, invoice_url: ?string}
     */
    public function changeSeats(Company $company, int $seats, ?Plan $plan = null): array
    {
        [$subscription, $item, $plan, $priceId, $max] = $this->changeContext($company, $plan);
        $this->assertSeats($company, $seats, $max);

        $current = (int) ($item->quantity ?? $company->seats ?? 0);
        $planChanges = $priceId !== $item->stripe_price;

        if (! $planChanges && $seats === $current) {
            throw new RuntimeException("You already have {$seats} employees on this plan.");
        }

        $chargeNow = $planChanges || $seats > $current;
        $result = $this->stripe->changeItem($subscription->stripe_id, $item->stripe_id, $priceId, $seats, $chargeNow);

        if ($result['paid']) {
            // Stripe has applied it. Recorded here as well as by the webhook so
            // the admin can add the new people straight away; the webhook then
            // writes the same values.
            $item->forceFill(['stripe_price' => $priceId, 'quantity' => $seats])->save();
            $subscription->forceFill(['stripe_price' => $priceId, 'quantity' => $seats])->save();
            $company->forceFill([
                'plan_id'          => $plan?->id ?? $company->plan_id,
                'seats'            => $seats,
                'seat_price_cents' => $this->rateForPrice($company, $priceId, $plan),
            ])->save();
        }

        return $result;
    }

    /** The open invoice's Stripe-hosted page, for "Pay now". */
    public function openInvoiceUrl(Company $company): ?string
    {
        $this->assertConfigured();

        if (! $company->hasStripeId()) {
            return null;
        }

        $invoices = $company->stripe()->invoices->all([
            'customer' => $company->stripe_id,
            'status'   => 'open',
            'limit'    => 1,
        ]);

        return $invoices->data[0]->hosted_invoice_url ?? null;
    }

    /** Stripe Customer Portal: card, invoices, cancel. */
    public function portalUrl(Company $company, string $returnUrl): string
    {
        $this->assertConfigured();

        return $company->billingPortalUrl($returnUrl);
    }

    /** Everything a billing screen shows, for the web page and the API alike. */
    public function summary(Company $company): array
    {
        $subscription = $this->liveSubscription($company);
        $company->loadMissing('plan');
        $action = $this->action($company);
        $limit = $company->seatLimit();
        $max = $company->maxEmployees();
        $next = (! $company->hasCustomDeal() && $company->plan) ? $company->plan->next() : null;
        $currency = $company->plan?->currency ?? 'USD';

        return [
            'status'         => $company->status,
            'billing_mode'   => $company->billing_mode,
            // In the company's own timezone, as the web page shows it: the app
            // displays this date as given, so a phone abroad does not show the
            // day after (seen: Nov 27 on the app, Nov 26 on the web).
            'paid_until'     => $company->paid_until?->copy()->timezone($company->tz())->toIso8601String(),
            'action'         => $action,
            'plan'           => $company->plan ? [
                'id'            => $company->plan->id,
                'name'          => $company->plan->name,
                'max_employees' => $max,
                'custom'        => $company->hasCustomDeal(),
            ] : null,
            // What the subscription bills per employee, which can be an older
            // price than the plan's current one (kept until a plan change).
            'price'          => $company->seat_price_cents !== null ? [
                'amount'   => $company->seat_price_cents,
                'currency' => $currency,
                'display'  => Plan::money($company->seat_price_cents, $currency) . ' / employee / year',
            ] : null,
            'seats'          => $company->seats,
            'seats_used'     => $company->activeEmployeeCount(),
            'seat_limit'     => $limit,
            'max_employees'  => $max,
            'yearly_total'   => ($company->seats !== null && $company->seat_price_cents !== null)
                ? Plan::money($company->seats * $company->seat_price_cents, $currency) . ' / year'
                : null,
            // Add employees / change plan: only on a paid-up plan subscription.
            // Never while suspended: paying more cannot lift a suspension.
            'can_change'     => $action === self::ACTION_MANAGE && $company->seats !== null && ! $company->isComplimentary()
                && $company->status !== Company::STATUS_SUSPENDED,
            'next_plan'      => $next?->toBillingArray(),
            'plans'          => $this->plansFor($company),
            'cancels_at_end' => (bool) ($subscription?->onGracePeriod()),
            'card'           => $company->pm_last_four
                ? ['brand' => $company->pm_type, 'last4' => $company->pm_last_four]
                : null,
            'configured'     => $this->configured(),
            'payments'       => $company->payments()->latest('occurred_at')->limit(20)->get()
                ->map(fn (CompanyPayment $p) => $p->toCustomerArray())->all(),
            // First steps after paying (SaaS onboarding), for the app's billing
            // screen. Empty while the company is held — paying comes first.
            'checklist'      => $company->allowsAccess()
                ? app(SetupChecklist::class)->for($company)
                : [],
        ];
    }

    /**
     * The plan a purchase is for and the most employees it allows.
     * A custom deal fixes both; otherwise $plan must be an active plan.
     *
     * @return array{0: ?Plan, 1: int}
     */
    private function resolvePlan(Company $company, ?Plan $plan): array
    {
        if ($company->hasCustomDeal()) {
            $plan = $company->plan;
            $max = $company->maxEmployees();

            if ($company->ratePriceCents() === null || $max === null) {
                throw new RuntimeException('Your custom plan is not finished yet. Please contact ' . config('app.name') . ' support.');
            }

            return [$plan, $max];
        }

        if ($plan === null || ! $plan->is_active) {
            throw new RuntimeException('Choose one of the plans.');
        }

        return [$plan, $plan->max_employees];
    }

    /** @return array{0: \Laravel\Cashier\Subscription, 1: \Laravel\Cashier\SubscriptionItem, 2: ?Plan, 3: string, 4: int} */
    private function changeContext(Company $company, ?Plan $plan): array
    {
        $this->assertConfigured();

        // A suspension is the platform owner's decision, not a payment state:
        // paying for more employees cannot lift it, so do not take the money.
        if ($company->status === Company::STATUS_SUSPENDED) {
            throw new RuntimeException('This company is suspended. Please contact ' . config('app.name') . ' support.');
        }

        $subscription = $this->liveSubscription($company);

        if ($subscription === null || $this->action($company) !== self::ACTION_MANAGE) {
            throw new RuntimeException('Employees can be added once the subscription is paid up.');
        }

        if ($subscription->onGracePeriod()) {
            throw new RuntimeException('This subscription is set to cancel. Resume it under "Manage" first.');
        }

        $item = $subscription->items()->first();

        if ($item === null) {
            throw new RuntimeException('This subscription could not be read. Please contact ' . config('app.name') . ' support.');
        }

        $current = $company->plan;
        $changingPlan = $plan !== null && $plan->id !== $current?->id;

        if ($changingPlan && $company->hasCustomDeal()) {
            throw new RuntimeException('Your plan was set up for you. Please contact ' . config('app.name') . ' support to change it.');
        }

        [$plan, $max] = $changingPlan || $current === null
            ? $this->resolvePlan($company, $plan ?? $current)
            : $this->resolvePlan($company, $current);

        // Same plan: keep the price this company bought at. A new plan: its
        // current price (or the deal's).
        $priceId = $changingPlan ? $this->pricing->priceIdFor($company, $plan) : $item->stripe_price;

        return [$subscription, $item, $plan, $priceId, $max];
    }

    private function assertSeats(Company $company, int $seats, int $max): void
    {
        if ($seats < 1) {
            throw new RuntimeException('Choose at least one employee.');
        }

        if ($seats > $max) {
            throw new RuntimeException("This plan covers up to {$max} employees. Choose a bigger plan, or contact " . config('app.name') . ' for more.');
        }

        $active = $company->activeEmployeeCount();

        if ($seats < $active) {
            throw new RuntimeException("You have {$active} active employees. Choose at least {$active}, or set people who have left to inactive first.");
        }
    }

    /** Per-employee cents behind a Stripe price: the deal's, the plan's, or what was paid before. */
    private function rateForPrice(Company $company, string $priceId, ?Plan $plan): ?int
    {
        return match (true) {
            $priceId === $company->custom_stripe_price_id => $company->custom_price_cents,
            $plan !== null && $priceId === $plan->stripe_price_id => $plan->price_cents,
            default => $company->seat_price_cents,
        };
    }

    private function assertConfigured(): void
    {
        if (! $this->configured()) {
            throw new RuntimeException('Payments are not set up yet. Contact KEMP support.');
        }
    }
}
