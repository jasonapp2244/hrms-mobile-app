<?php

namespace Tests\Feature\Saas;

use App\Models\ActivityLog;
use App\Models\Company;
use App\Notifications\CompanyReady;
use Illuminate\Support\Facades\Notification;

/**
 * Stripe's word, through the real webhook route, signed the way Stripe signs
 * it. Nothing here calls Stripe: the events Cashier handles for itself are
 * left to it, and these are the ones that move a company's status.
 */
class StripeWebhookTest extends SaasTestCase
{
    private const SECRET = 'whsec_test_secret';

    protected function setUp(): void
    {
        parent::setUp();
        config(['cashier.webhook.secret' => self::SECRET]);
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
        return [
            'id' => $id ?? 'evt_' . bin2hex(random_bytes(6)),
            'object' => 'event',
            'type' => $type,
            'data' => ['object' => $object],
        ];
    }

    private function invoice(Company $company, int $periodEnd, string $reason = 'subscription_cycle'): array
    {
        return [
            'object' => 'invoice', 'customer' => $company->stripe_id,
            'billing_reason' => $reason, 'subscription' => 'sub_123',
            'lines' => ['data' => [['period' => ['end' => $periodEnd]]]],
        ];
    }

    private function stripeCompany(string $status = Company::STATUS_PENDING): Company
    {
        $c = $this->company(status: $status)['company'];
        $c->forceFill(['stripe_id' => 'cus_' . $c->id])->save();

        return $c->fresh();
    }

    public function test_an_unsigned_webhook_is_refused(): void
    {
        $this->postJson('/stripe/webhook', ['type' => 'invoice.paid'])->assertForbidden();
    }

    public function test_a_webhook_signed_with_the_wrong_secret_is_refused(): void
    {
        $company = $this->stripeCompany();
        $payload = json_encode($this->event('invoice.paid', $this->invoice($company, now()->addYear()->timestamp, 'subscription_create')));
        $t = time();
        $forged = hash_hmac('sha256', "{$t}.{$payload}", 'whsec_somebody_else');

        $this->call('POST', '/stripe/webhook', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => "t={$t},v1={$forged}", 'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertForbidden();

        $this->assertSame(Company::STATUS_PENDING, $company->fresh()->status);
    }

    /**
     * Regression: Cashier only verifies when STRIPE_WEBHOOK_SECRET is set, so
     * with it empty a forged "invoice.paid" switched a company on for free.
     */
    public function test_with_no_signing_secret_every_webhook_is_refused(): void
    {
        config(['cashier.webhook.secret' => null]);
        $company = $this->stripeCompany();

        $this->postJson('/stripe/webhook', $this->event('invoice.paid', $this->invoice($company, now()->addYear()->timestamp, 'subscription_create')))
            ->assertStatus(503);

        $this->assertSame(Company::STATUS_PENDING, $company->fresh()->status);
    }

    public function test_the_first_payment_activates_a_sign_up_and_mails_the_owner(): void
    {
        Notification::fake();
        $company = $this->stripeCompany();
        $end = now()->addYear()->timestamp;

        $this->send($this->event('invoice.paid', $this->invoice($company, $end, 'subscription_create')))->assertOk();

        $company->refresh();
        $this->assertSame(Company::STATUS_ACTIVE, $company->status);
        $this->assertSame(Company::BILLING_STRIPE, $company->billing_mode);
        $this->assertSame($end, $company->paid_until->timestamp);

        Notification::assertSentTo($company->owner, CompanyReady::class);
    }

    public function test_the_same_event_delivered_twice_changes_things_once(): void
    {
        $company = $this->stripeCompany();
        $event = $this->event('invoice.paid', $this->invoice($company, now()->addYear()->timestamp), 'evt_once');

        $this->send($event)->assertOk();
        $this->send($event)->assertOk();

        $this->assertSame(1, ActivityLog::where('company_id', $company->id)
            ->where('event', ActivityLog::COMPANY_STATUS_CHANGED)->count());
    }

    public function test_a_failed_renewal_starts_the_grace_week(): void
    {
        $company = $this->stripeCompany(Company::STATUS_ACTIVE);

        $this->send($this->event('invoice.payment_failed', $this->invoice($company, now()->timestamp)))->assertOk();

        $company->refresh();
        $this->assertSame(Company::STATUS_PAST_DUE, $company->status);
        $this->assertNotNull($company->past_due_since);
        $this->assertTrue($company->allowsAccess());
    }

    public function test_paying_the_open_invoice_lifts_a_suspension(): void
    {
        $company = $this->stripeCompany(Company::STATUS_SUSPENDED);

        $this->send($this->event('invoice.paid', $this->invoice($company, now()->addYear()->timestamp)))->assertOk();

        $this->assertSame(Company::STATUS_ACTIVE, $company->fresh()->status);
    }

    public function test_the_subscription_ending_cancels_the_company(): void
    {
        $company = $this->stripeCompany(Company::STATUS_ACTIVE);

        $this->send($this->event('customer.subscription.deleted', [
            'object' => 'subscription', 'id' => 'sub_123', 'customer' => $company->stripe_id,
        ]))->assertOk();

        $company->refresh();
        $this->assertSame(Company::STATUS_CANCELLED, $company->status);
        $this->assertFalse($company->allowsAccess());
    }

    public function test_a_one_off_invoice_does_not_extend_access(): void
    {
        $company = $this->stripeCompany();

        $this->send($this->event('invoice.paid', [
            'object' => 'invoice', 'customer' => $company->stripe_id, 'billing_reason' => 'manual',
        ]))->assertOk();

        $this->assertSame(Company::STATUS_PENDING, $company->fresh()->status);
    }

    public function test_an_event_for_an_unknown_customer_is_ignored(): void
    {
        $company = $this->stripeCompany();

        $this->send($this->event('invoice.paid', [
            'object' => 'invoice', 'customer' => 'cus_somebody_else', 'billing_reason' => 'subscription_create',
            'subscription' => 'sub_x',
        ]))->assertOk();

        $this->assertSame(Company::STATUS_PENDING, $company->fresh()->status);
    }
}
