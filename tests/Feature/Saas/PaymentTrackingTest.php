<?php

namespace Tests\Feature\Saas;

use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\CompanyPayment;
use App\Models\Plan;
use App\Models\PlatformAdmin;
use App\Notifications\PlatformAlert;
use App\Services\StripeGateway;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

/**
 * Every payment in the platform owner's log: written by the Stripe webhook,
 * the backfill and the daily reconcile — once each — and shown, filtered and
 * exported on the platform's Payments page.
 */
class PaymentTrackingTest extends SaasTestCase
{
    private const SECRET = 'whsec_test_secret';

    private FakeStripeGateway $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cashier.webhook.secret' => self::SECRET,
            'cashier.secret'         => 'sk_test_fake',
            'billing.platform_notify' => 'owner@example.com',
        ]);
        $this->stripe = new FakeStripeGateway;
        $this->app->instance(StripeGateway::class, $this->stripe);
    }

    private function send(array $event): \Illuminate\Testing\TestResponse
    {
        $payload = json_encode($event);
        $t = time();
        $sig = hash_hmac('sha256', "{$t}.{$payload}", self::SECRET);

        return $this->call('POST', '/stripe/webhook', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => "t={$t},v1={$sig}",
            'CONTENT_TYPE'          => 'application/json',
        ], $payload);
    }

    private function event(string $type, array $object, ?string $id = null): array
    {
        return ['id' => $id ?? 'evt_' . bin2hex(random_bytes(6)), 'object' => 'event', 'type' => $type, 'data' => ['object' => $object]];
    }

    private function stripeCompany(string $status = Company::STATUS_ACTIVE): Company
    {
        $c = $this->company(status: $status)['company'];
        $c->forceFill(['stripe_id' => 'cus_' . $c->id, 'plan_id' => Plan::where('name', 'Tier 1')->value('id'), 'seats' => 20, 'seat_price_cents' => 800, 'paid_until' => now()->addMonths(6)])->save();

        return $c->fresh();
    }

    /** An invoice the way Stripe's current API shapes it. */
    private function invoice(Company $c, string $reason, int $amount, array $lines, array $extra = []): array
    {
        return $extra + [
            'id' => 'in_' . bin2hex(random_bytes(4)), 'object' => 'invoice', 'customer' => $c->stripe_id,
            'billing_reason' => $reason, 'currency' => 'usd',
            'amount_paid' => $amount, 'amount_due' => $amount, 'total' => $amount, 'attempt_count' => 1,
            'parent' => ['subscription_details' => ['subscription' => 'sub_1']],
            'hosted_invoice_url' => 'https://invoice.stripe.test/x', 'invoice_pdf' => 'https://invoice.stripe.test/x.pdf',
            'status_transitions' => ['paid_at' => now()->timestamp],
            'payments' => ['data' => [['payment' => ['payment_intent' => 'pi_' . $amount]]]],
            'lines' => ['data' => $lines],
        ];
    }

    private function line(int $quantity, int $amount, string $price = 'price_t1', ?int $end = null): array
    {
        return ['amount' => $amount, 'quantity' => $quantity,
            'pricing' => ['price_details' => ['price' => $price]],
            'period' => ['start' => now()->timestamp, 'end' => $end ?? now()->addYear()->timestamp]];
    }

    // ---- the webhook writes the log ------------------------------------

    public function test_the_first_payment_is_logged_once_however_often_stripe_sends_it(): void
    {
        $c = $this->stripeCompany(Company::STATUS_PENDING);
        $invoice = $this->invoice($c, 'subscription_create', 16000, [$this->line(20, 16000)]);

        $this->send($this->event('invoice.paid', $invoice, 'evt_a'))->assertOk();
        $this->send($this->event('invoice.paid', $invoice, 'evt_b'))->assertOk();   // a different event, same invoice

        $this->assertSame(1, CompanyPayment::count());
        $p = CompanyPayment::first();
        $this->assertSame(['first_payment', 'paid', 16000, 20, 'Tier 1', 'pi_16000'], [$p->type, $p->status, $p->amount_cents, $p->seats_after, $p->plan_name, $p->stripe_payment_intent]);
        $this->assertSame(Company::STATUS_ACTIVE, $c->fresh()->status);
    }

    public function test_adding_employees_is_logged_and_leaves_status_and_renewal_date_alone(): void
    {
        Notification::fake();
        $c = $this->stripeCompany();
        $paidUntil = $c->paid_until->timestamp;

        $invoice = $this->invoice($c, 'subscription_update', 2000, [
            $this->line(20, -8000, 'price_t1', now()->addMonths(6)->timestamp),
            $this->line(25, 10000, 'price_t1', now()->addMonths(6)->timestamp),
        ]);
        $this->send($this->event('invoice.paid', $invoice))->assertOk();

        $p = CompanyPayment::sole();
        $this->assertSame(['add_employees', 2000, 20, 25], [$p->type, $p->amount_cents, $p->seats_before, $p->seats_after]);
        $c->refresh();
        $this->assertSame([Company::STATUS_ACTIVE, $paidUntil], [$c->status, $c->paid_until->timestamp]);

        Notification::assertSentOnDemand(PlatformAlert::class, fn (PlatformAlert $n) => $n->kind === 'seats_paid' && $n->details['after'] === 25);
        // Not a "renewal paid" or "payment received" email.
        Notification::assertNotSentTo($c->owner, \App\Notifications\CompanyBillingNotice::class);
    }

    public function test_a_plan_change_is_logged_as_one(): void
    {
        $c = $this->stripeCompany();

        $this->send($this->event('invoice.paid', $this->invoice($c, 'subscription_update', 30000, [
            $this->line(25, -10000, 'price_t1'), $this->line(30, 40000, 'price_t2'),
        ])))->assertOk();

        $this->assertSame('change_plan', CompanyPayment::sole()->type);
    }

    public function test_a_failed_add_employees_payment_is_logged_and_does_not_start_a_grace_week(): void
    {
        Notification::fake();
        $c = $this->stripeCompany();

        $this->send($this->event('invoice.payment_failed', $this->invoice($c, 'subscription_update', 2000, [
            $this->line(20, -8000), $this->line(25, 10000),
        ])))->assertOk();

        $this->assertSame(['failed', 'add_employees'], [CompanyPayment::sole()->status, CompanyPayment::sole()->type]);
        $c->refresh();
        $this->assertSame([Company::STATUS_ACTIVE, 20], [$c->status, $c->seats]);
        Notification::assertSentOnDemand(PlatformAlert::class, fn (PlatformAlert $n) => $n->kind === 'seats_failed');
    }

    public function test_a_renewal_that_failed_then_was_paid_is_one_pay_now_row(): void
    {
        $c = $this->stripeCompany();
        $invoice = $this->invoice($c, 'subscription_cycle', 16000, [$this->line(20, 16000)]);

        $this->send($this->event('invoice.payment_failed', $invoice))->assertOk();
        $this->assertSame(Company::STATUS_PAST_DUE, $c->fresh()->status);
        $this->assertSame('failed', CompanyPayment::sole()->status);
        $this->assertNotNull(CompanyPayment::sole()->failure_reason);

        $this->send($this->event('invoice.paid', $invoice + ['attempt_count' => 2]))->assertOk();

        $p = CompanyPayment::sole();
        $this->assertSame(['paid', 'pay_now', null], [$p->status, $p->type, $p->failure_reason]);
        $this->assertSame(Company::STATUS_ACTIVE, $c->fresh()->status);
    }

    public function test_an_on_time_renewal_is_a_renewal(): void
    {
        $c = $this->stripeCompany();

        $this->send($this->event('invoice.paid', $this->invoice($c, 'subscription_cycle', 16000, [$this->line(20, 16000)])))->assertOk();

        $this->assertSame(['renewal', 20, 20], [CompanyPayment::sole()->type, CompanyPayment::sole()->seats_after, $c->fresh()->seats]);
    }

    public function test_a_refund_marks_the_payment(): void
    {
        $c = $this->stripeCompany();
        $this->send($this->event('invoice.paid', $this->invoice($c, 'subscription_cycle', 16000, [$this->line(20, 16000)])))->assertOk();

        // Part first, then the rest.
        $charge = ['id' => 'ch_1', 'object' => 'charge', 'customer' => $c->stripe_id, 'payment_intent' => 'pi_16000', 'amount' => 16000];
        $this->send($this->event('charge.refunded', $charge + ['amount_refunded' => 5000]))->assertOk();
        $this->assertSame(['paid', 5000], [CompanyPayment::sole()->status, CompanyPayment::sole()->refunded_cents]);

        $this->send($this->event('charge.refunded', $charge + ['amount_refunded' => 16000]))->assertOk();
        $this->assertSame('refunded', CompanyPayment::sole()->status);
    }

    /**
     * Seen on the Stripe sandbox 2026-11-27: a real webhook invoice carries no
     * `payments`, `charge` or `payment_intent` (API 2025-03-31 and later), and
     * a real charge carries no `invoice`. The refund was accepted (200) and
     * matched nothing, so the row stayed "paid".
     */
    public function test_a_refund_is_matched_when_the_webhook_invoice_names_no_payment(): void
    {
        $c = $this->stripeCompany();
        $invoice = $this->invoice($c, 'subscription_update', 4000, [$this->line(10, -8000), $this->line(15, 12000)]);
        unset($invoice['payments']);
        $this->stripe->paymentIntents[$invoice['id']] = 'pi_live_shape';

        $this->send($this->event('invoice.paid', $invoice))->assertOk();
        $this->assertSame('pi_live_shape', CompanyPayment::sole()->stripe_payment_intent);

        $charge = ['id' => 'ch_9', 'object' => 'charge', 'customer' => $c->stripe_id, 'payment_intent' => 'pi_live_shape', 'amount' => 4000, 'amount_refunded' => 4000];
        $this->send($this->event('charge.refunded', $charge))->assertOk();

        $this->assertSame(['refunded', 4000], [CompanyPayment::sole()->status, CompanyPayment::sole()->refunded_cents]);
    }

    public function test_a_refund_for_a_row_written_without_the_payment_id_is_found_through_stripe(): void
    {
        $c = $this->stripeCompany();
        $row = $this->payment($c, ['stripe_invoice_id' => 'in_old', 'stripe_payment_intent' => null, 'stripe_charge_id' => null, 'amount_cents' => 4000, 'status' => 'paid']);
        $this->stripe->paymentIntents['in_old'] = 'pi_old';

        $this->send($this->event('charge.refunded', ['id' => 'ch_old', 'object' => 'charge', 'customer' => $c->stripe_id, 'payment_intent' => 'pi_old', 'amount_refunded' => 4000]))->assertOk();

        $row->refresh();
        $this->assertSame(['refunded', 'pi_old', 'ch_old'], [$row->status, $row->stripe_payment_intent, $row->stripe_charge_id]);
    }

    public function test_a_failed_add_employees_charge_is_not_retried_by_stripe_on_its_own(): void
    {
        $c = $this->stripeCompany();
        $invoice = $this->invoice($c, 'subscription_update', 3600, [$this->line(15, -8000), $this->line(17, 10000)]);

        $this->send($this->event('invoice.payment_failed', $invoice))->assertOk();

        $this->assertSame([$invoice['id']], $this->stripe->stoppedRetries);
    }

    public function test_a_renewal_that_fails_keeps_stripes_retries(): void
    {
        $c = $this->stripeCompany();

        $this->send($this->event('invoice.payment_failed', $this->invoice($c, 'subscription_cycle', 16000, [$this->line(20, 16000)])))->assertOk();

        $this->assertSame([], $this->stripe->stoppedRetries);
    }

    public function test_an_unpaid_change_that_expires_voids_its_open_invoice(): void
    {
        $c = $this->stripeCompany();
        $invoice = $this->invoice($c, 'subscription_update', 9000, [$this->line(15, -8000), $this->line(20, 17000)]);
        $this->send($this->event('invoice.payment_failed', $invoice))->assertOk();
        $this->stripe->openInvoices = [$invoice['id']];

        $subscription = ['id' => 'sub_1', 'object' => 'subscription', 'customer' => $c->stripe_id, 'pending_update' => null,
            'latest_invoice' => $invoice['id'], 'status' => 'active',
            'items' => ['data' => [['id' => 'si_1', 'quantity' => 15, 'price' => ['id' => 'price_t1', 'product' => 'prod_1', 'metadata' => []]]]]];
        $this->send(['id' => 'evt_exp', 'object' => 'event', 'type' => 'customer.subscription.updated',
            'data' => ['object' => $subscription, 'previous_attributes' => ['pending_update' => ['expires_at' => now()->timestamp]]]])->assertOk();

        $this->assertSame([$invoice['id']], $this->stripe->voided);
        $this->assertStringContainsString('nothing was charged', CompanyPayment::sole()->failure_reason);
    }

    /** Seen 2026-11-27: a 3-D Secure card read "Failed" until the customer confirmed. */
    public function test_a_charge_waiting_for_3d_secure_says_so_and_becomes_paid(): void
    {
        $c = $this->stripeCompany();
        $invoice = $this->invoice($c, 'subscription_update', 4000, [$this->line(10, -8000), $this->line(15, 12000)]);

        $this->send($this->event('invoice.payment_failed', $invoice))->assertOk();
        $this->send($this->event('invoice.payment_action_required', $invoice))->assertOk();

        $p = CompanyPayment::sole();
        $this->assertSame(['action_required', 'Needs confirmation'], [$p->status, $p->statusLabel()]);
        // Builds already on phones only know paid / failed / refunded.
        $this->assertSame(['failed', 'action_required'], [$p->toCustomerArray()['status'], $p->toCustomerArray()['state']]);

        $this->send($this->event('invoice.paid', $invoice))->assertOk();
        $this->assertSame(['paid', null], [CompanyPayment::sole()->status, CompanyPayment::sole()->failure_reason]);
    }

    public function test_an_invoice_stripe_voids_is_cancelled_not_failed(): void
    {
        $c = $this->stripeCompany();
        $invoice = $this->invoice($c, 'subscription_update', 3600, [$this->line(15, -8000), $this->line(17, 10000)]);
        $this->send($this->event('invoice.payment_failed', $invoice))->assertOk();

        $this->send($this->event('invoice.voided', $invoice + ['status' => 'void']))->assertOk();

        $p = CompanyPayment::sole();
        $this->assertSame(['void', 0], [$p->status, $p->netCents()]);
        $this->assertStringContainsString('nothing was charged', $p->failure_reason);
    }

    public function test_a_void_event_never_touches_a_paid_payment(): void
    {
        $c = $this->stripeCompany();
        $invoice = $this->invoice($c, 'subscription_cycle', 16000, [$this->line(20, 16000)]);
        $this->send($this->event('invoice.paid', $invoice))->assertOk();

        $this->send($this->event('invoice.voided', $invoice))->assertOk();
        $this->send($this->event('invoice.payment_action_required', $invoice))->assertOk();

        $this->assertSame('paid', CompanyPayment::sole()->status);
    }

    public function test_a_change_that_was_paid_voids_nothing(): void
    {
        $c = $this->stripeCompany();
        $subscription = ['id' => 'sub_1', 'object' => 'subscription', 'customer' => $c->stripe_id, 'pending_update' => null,
            'latest_invoice' => 'in_paid', 'status' => 'active',
            'items' => ['data' => [['id' => 'si_1', 'quantity' => 15, 'price' => ['id' => 'price_t1', 'product' => 'prod_1', 'metadata' => []]]]]];

        $this->send(['id' => 'evt_paid', 'object' => 'event', 'type' => 'customer.subscription.updated',
            'data' => ['object' => $subscription, 'previous_attributes' => ['pending_update' => ['expires_at' => now()->timestamp]]]])->assertOk();

        $this->assertSame([], $this->stripe->voided);
    }

    public function test_the_subscription_keeps_plan_and_seats_in_step_only_for_plan_prices(): void
    {
        $c = $this->stripeCompany();
        $tier2 = Plan::where('name', 'Tier 2')->first();
        $sub = fn (array $price, int $qty, array $extra = []) => $extra + [
            'id' => 'sub_1', 'object' => 'subscription', 'customer' => $c->stripe_id, 'status' => 'active',
            'cancel_at_period_end' => false, 'items' => ['data' => [['id' => 'si_1', 'quantity' => $qty, 'price' => $price]]],
        ];

        $this->send($this->event('customer.subscription.updated', $sub(['id' => 'price_t2', 'unit_amount' => 1800, 'metadata' => ['plan_id' => (string) $tier2->id]], 40)));
        $c->refresh();
        $this->assertSame([$tier2->id, 40, 1800], [$c->plan_id, $c->seats, $c->seat_price_cents]);

        // A change still waiting for its payment is not applied yet.
        $this->send($this->event('customer.subscription.updated', $sub(['id' => 'price_t2', 'unit_amount' => 1800, 'metadata' => ['plan_id' => (string) $tier2->id]], 45, ['pending_update' => ['subscription_items' => []]])));
        $this->assertSame(40, $c->fresh()->seats);

        // The earlier flat price (no plan in its metadata) never becomes a 1-employee limit.
        $legacy = $this->company('Legacy')['company'];
        $legacy->forceFill(['stripe_id' => 'cus_legacy'])->save();
        $this->send($this->event('customer.subscription.updated', [
            'id' => 'sub_l', 'object' => 'subscription', 'customer' => 'cus_legacy', 'status' => 'active',
            'items' => ['data' => [['id' => 'si_l', 'quantity' => 1, 'price' => ['id' => 'price_annual', 'unit_amount' => 49900, 'metadata' => []]]]],
        ]));
        $this->assertNull($legacy->fresh()->seats);
    }

    // ---- the platform's Payments page ----------------------------------

    private function owner(): PlatformAdmin
    {
        return PlatformAdmin::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'a-very-long-password']);
    }

    private function payment(Company $c, array $attributes): CompanyPayment
    {
        return CompanyPayment::create($attributes + [
            'company_id' => $c->id, 'company_name' => $c->name, 'type' => 'renewal', 'status' => 'paid',
            'amount_cents' => 16000, 'currency' => 'USD', 'occurred_at' => now(),
        ]);
    }

    public function test_the_payments_page_lists_filters_and_totals(): void
    {
        $owner = $this->owner();
        $a = $this->stripeCompany();
        $b = $this->company('Brookside')['company'];
        $this->payment($a, ['amount_cents' => 16000]);
        $this->payment($b, ['type' => 'add_employees', 'amount_cents' => 2000, 'seats_before' => 20, 'seats_after' => 25]);
        $this->payment($b, ['status' => 'failed', 'amount_cents' => 9900, 'failure_reason' => 'Card declined (attempt 1)']);
        $this->payment($a, ['status' => 'refunded', 'amount_cents' => 1000, 'refunded_cents' => 1000]);

        $this->actingAs($owner, 'platform')->get(route('platform.payments.index'))
            ->assertOk()
            ->assertSee('$180.00')                 // collected: 160 + 20, the refund nets to 0, the failure is not money
            ->assertSee('Card declined (attempt 1)')
            ->assertSee('20 → 25', false);

        $this->actingAs($owner, 'platform')->get(route('platform.payments.index', ['type' => 'add_employees']))
            ->assertOk()->assertSee('1 payment(s)');
        $this->actingAs($owner, 'platform')->get(route('platform.payments.index', ['status' => 'failed', 'q' => 'Brook']))
            ->assertOk()->assertSee('1 payment(s)');
    }

    public function test_the_csv_has_every_filtered_payment_and_cannot_run_formulas(): void
    {
        $owner = $this->owner();
        $c = $this->company('=HYPERLINK("x")')['company'];
        $this->payment($c, ['type' => 'manual', 'method' => 'Cash', 'note' => '+cmd']);

        $csv = $this->actingAs($owner, 'platform')->get(route('platform.payments.export'))->assertOk()->streamedContent();

        $this->assertStringContainsString('Date,Company,Type,Status,Amount', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString("'+cmd", $csv);
        $this->assertStringContainsString('160.00', $csv);
    }

    public function test_the_overdue_renewals_and_unpaid_tabs(): void
    {
        $owner = $this->owner();

        $late = $this->stripeCompany(Company::STATUS_PAST_DUE);
        $late->forceFill(['past_due_since' => now()->subDays(5)])->save();
        $this->payment($late, ['status' => 'failed', 'amount_cents' => 16000]);

        $soon = $this->company('Soonrenew')['company'];
        $soon->forceFill(['paid_until' => now()->addDays(20), 'seats' => 10, 'seat_price_cents' => 1800])->save();

        $this->company('Neverpaid', Company::STATUS_PENDING);

        $this->actingAs($owner, 'platform')->get(route('platform.payments.index', ['tab' => 'overdue']))
            ->assertOk()->assertSee($late->name)->assertSee('$160.00')->assertSee('>2<', false);   // 7-day grace, 5 gone

        $this->actingAs($owner, 'platform')->get(route('platform.payments.index', ['tab' => 'renewals']))
            ->assertOk()->assertSee('Soonrenew')->assertSee('$180.00');   // 10 × $18

        $this->actingAs($owner, 'platform')->get(route('platform.payments.index', ['tab' => 'unpaid']))
            ->assertOk()->assertSee('Neverpaid');
    }

    public function test_a_manual_payment_is_recorded_with_who_entered_it_and_can_extend_the_paid_date(): void
    {
        Notification::fake();
        $owner = $this->owner();
        PlatformAdmin::create(['name' => 'Partner', 'email' => 'partner@example.com', 'password' => 'a-very-long-password']);
        config(['billing.platform_notify' => 'owner@example.com,partner@example.com']);
        $c = $this->company('Dealerco', Company::STATUS_PENDING)['company'];

        $this->actingAs($owner, 'platform')->post(route('platform.companies.payments.store', $c), [
            'amount' => '450', 'paid_on' => now()->toDateString(), 'method' => 'Bank transfer',
            'note' => 'Ref 7781', 'seats' => 25, 'extend_until' => now()->addYear()->toDateString(),
        ])->assertRedirect()->assertSessionHas('success');

        $p = CompanyPayment::sole();
        $this->assertSame(['manual', 'paid', 45000, 'Bank transfer', 'Ref 7781', $owner->id, 25], [$p->type, $p->status, $p->amount_cents, $p->method, $p->note, $p->recorded_by, $p->seats_after]);
        $c->refresh();
        $this->assertSame([Company::STATUS_ACTIVE, 25], [$c->status, $c->seats]);
        $this->assertTrue($c->paid_until->isSameDay(now()->addYear()));
        $this->assertStringContainsString('manual payment of $450.00', ActivityLog::where('company_id', $c->id)->latest('id')->value('description'));

        // The other platform recipient is told; the one who typed it in is not.
        Notification::assertSentOnDemand(PlatformAlert::class, fn (PlatformAlert $n, $channels, AnonymousNotifiable $to) => $n->kind === 'manual_payment'
            && $to->routes['mail'] === ['partner@example.com']);

        $this->actingAs($owner, 'platform')->get(route('platform.companies.show', $c))
            ->assertOk()->assertSee('Ref 7781')->assertSee('by owner@example.com');
    }

    public function test_the_platform_panel_writes_its_actions_to_the_activity_log(): void
    {
        // Regression: with the platform guard signed in, entries were dropped.
        $owner = $this->owner();
        $c = $this->company()['company'];

        $this->actingAs($owner, 'platform')->put(route('platform.companies.modules', $c), ['modules' => ['leave']]);

        $this->assertTrue(ActivityLog::where('company_id', $c->id)->where('description', 'like', 'Platform owner set modules%')->exists());
    }

    public function test_the_companies_list_shows_plan_revenue_and_over_limit_companies(): void
    {
        $owner = $this->owner();
        $a = $this->stripeCompany();                 // 20 × $8 = $160
        $over = $this->company('Overfull')['company'];
        $over->forceFill(['seats' => 0, 'seat_price_cents' => 800, 'paid_until' => now()->addMonth()])->save();   // 1 active, 0 paid
        $this->payment($a, ['amount_cents' => 16000]);

        $this->actingAs($owner, 'platform')->get(route('platform.companies.index'))
            ->assertOk()
            ->assertSee('Yearly revenue (plans)')->assertSee('$160.00')
            ->assertSee('More active employees than paid for');
    }

    // ---- backfill and reconcile -----------------------------------------

    public function test_import_and_reconcile_add_each_stripe_invoice_once(): void
    {
        $c = $this->stripeCompany();
        $this->stripe->invoices = [
            $this->invoice($c, 'subscription_create', 16000, [$this->line(20, 16000)], ['status' => 'paid']),
            $this->invoice($c, 'subscription_cycle', 16000, [$this->line(20, 16000)], ['status' => 'open', 'attempt_count' => 1]),
            $this->invoice($c, 'subscription_cycle', 16000, [$this->line(20, 16000)], ['status' => 'draft']),
            $this->invoice($c, 'manual', 500, [], ['status' => 'paid', 'parent' => null]),   // not a subscription invoice
        ];

        $this->artisan('emp:payments-import')->expectsOutputToContain('2 payment(s) added')->assertSuccessful();
        $this->artisan('emp:payments-reconcile')->expectsOutputToContain('0 payment(s) added, 0 updated')->assertSuccessful();

        $this->assertSame(['paid', 'failed'], CompanyPayment::orderBy('id')->pluck('status')->all());
    }

    public function test_import_without_stripe_keys_does_nothing(): void
    {
        config(['cashier.secret' => null]);

        $this->artisan('emp:payments-import')->expectsOutputToContain('not configured')->assertSuccessful();
    }
}
