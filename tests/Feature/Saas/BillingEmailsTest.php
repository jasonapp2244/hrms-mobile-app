<?php

namespace Tests\Feature\Saas;

use App\Models\Company;
use App\Models\PlatformAdmin;
use App\Notifications\CompanyBillingNotice;
use App\Notifications\CompanyReady;
use App\Notifications\PlatformAlert;
use App\Notifications\SignupCode;
use App\Services\BillingNotifier;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

/**
 * Every subscription email, to both sides: the customer's admins, and the
 * KEMP owner (platform admins, or PLATFORM_NOTIFY_EMAIL). Driven through the
 * real entry points — the signed Stripe webhook, the sign-up API, the sweep
 * and the platform panel — not by calling the notifier directly.
 */
class BillingEmailsTest extends SaasTestCase
{
    private const SECRET = 'whsec_test_secret';

    protected function setUp(): void
    {
        parent::setUp();
        config(['cashier.webhook.secret' => self::SECRET, 'billing.platform_notify' => null]);
        PlatformAdmin::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'a-very-long-password']);
        Notification::fake();
    }

    // ---- helpers ------------------------------------------------------------------------

    private function webhook(string $type, array $object, array $previous = []): void
    {
        $event = ['id' => 'evt_' . bin2hex(random_bytes(6)), 'object' => 'event', 'type' => $type, 'data' => ['object' => $object]];
        if ($previous !== []) {
            $event['data']['previous_attributes'] = $previous;
        }
        $payload = json_encode($event);
        $t = time();

        $this->call('POST', '/stripe/webhook', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => "t={$t},v1=" . hash_hmac('sha256', "{$t}.{$payload}", self::SECRET),
            'CONTENT_TYPE'          => 'application/json',
        ], $payload)->assertOk();
    }

    private function invoice(Company $c, string $reason = 'subscription_cycle'): array
    {
        return [
            'object' => 'invoice', 'customer' => $c->stripe_id, 'billing_reason' => $reason,
            'subscription' => 'sub_123', 'amount_paid' => 49900, 'currency' => 'usd',
            'hosted_invoice_url' => 'https://invoice.stripe.com/i/test',
            'lines' => ['data' => [['period' => ['end' => now()->addYear()->timestamp]]]],
        ];
    }

    /** @return array{company: Company, admin: \App\Models\User, hr: \App\Models\User} */
    private function stripeCompany(string $status = Company::STATUS_ACTIVE): array
    {
        $c = $this->company(status: $status);
        $c['company']->forceFill(['stripe_id' => 'cus_' . $c['company']->id, 'paid_until' => now()->addMonth()])->save();
        $c['company'] = $c['company']->fresh();

        return $c;
    }

    private function assertCustomerGot(array $c, string $kind): void
    {
        Notification::assertSentTo($c['admin'], CompanyBillingNotice::class, fn ($n) => $n->kind === $kind);
        // Billing news is for whoever pays, not for HR or staff.
        Notification::assertNotSentTo($c['hr'], CompanyBillingNotice::class);
    }

    private function assertPlatformGot(string $kind, ?callable $also = null): void
    {
        Notification::assertSentOnDemand(PlatformAlert::class, function (PlatformAlert $n, array $channels, AnonymousNotifiable $to) use ($kind, $also) {
            return $n->kind === $kind
                && in_array('owner@example.com', (array) $to->routes['mail'], true)
                && ($also === null || $also($n));
        });
    }

    // ---- sign-up and the first payment ----------------------------------------------------

    public function test_a_new_sign_up_alerts_the_platform_owner(): void
    {
        $token = $this->postJson('/api/v1/signup', [
            'company_name' => 'Northwind Cleaning', 'name' => 'Olivia Carter',
            'email' => 'olivia.carter@example.com', 'password' => 'a-long-password', 'timezone' => 'America/Chicago',
        ])->assertCreated()->json('signup_token');

        $code = null;
        Notification::assertSentOnDemand(SignupCode::class, function (SignupCode $n) use (&$code) {
            $code = $n->code;

            return true;
        });

        $this->postJson('/api/v1/signup/confirm', ['signup_token' => $token, 'code' => $code, 'device_name' => 'phone'])->assertOk();

        $this->assertPlatformGot('signup', fn ($n) => $n->details['company'] === 'Northwind Cleaning'
            && $n->details['owner'] === 'olivia.carter@example.com');
    }

    public function test_the_first_payment_mails_the_customer_ready_and_the_owner_the_money(): void
    {
        $c = $this->stripeCompany(Company::STATUS_PENDING);

        $this->webhook('invoice.paid', $this->invoice($c['company'], 'subscription_create'));

        Notification::assertSentTo($c['admin'], CompanyReady::class);
        Notification::assertNotSentTo($c['admin'], CompanyBillingNotice::class);
        $this->assertPlatformGot('first_payment', fn ($n) => $n->details['amount'] === '$499.00');
    }

    // ---- renewals ---------------------------------------------------------------------------

    public function test_a_renewal_sends_a_receipt_and_tells_the_owner(): void
    {
        $c = $this->stripeCompany();

        $this->webhook('invoice.paid', $this->invoice($c['company']));

        $this->assertCustomerGot($c, 'payment_received');
        Notification::assertSentTo($c['admin'], CompanyBillingNotice::class, fn ($n) => $n->details['amount'] === '$499.00'
            && $n->details['invoice_url'] === 'https://invoice.stripe.com/i/test');
        $this->assertPlatformGot('renewal_paid');
    }

    public function test_a_failed_renewal_warns_both_sides(): void
    {
        $c = $this->stripeCompany();

        $this->webhook('invoice.payment_failed', $this->invoice($c['company']));

        $this->assertSame(Company::STATUS_PAST_DUE, $c['company']->fresh()->status);
        $this->assertCustomerGot($c, 'payment_failed');
        $this->assertPlatformGot('payment_failed');
    }

    public function test_the_sweep_pausing_an_unpaid_company_tells_both_sides(): void
    {
        $c = $this->stripeCompany(Company::STATUS_PAST_DUE);
        $c['company']->forceFill(['past_due_since' => now()->subDays(8)])->save();

        $this->artisan('emp:billing-sweep')->assertSuccessful();

        $this->assertSame(Company::STATUS_SUSPENDED, $c['company']->fresh()->status);
        $this->assertCustomerGot($c, 'suspended');
        $this->assertPlatformGot('suspended', fn ($n) => str_contains((string) $n->details['reason'], 'not paid'));
    }

    public function test_paying_after_a_pause_welcomes_the_customer_back(): void
    {
        $c = $this->stripeCompany(Company::STATUS_SUSPENDED);

        $this->webhook('invoice.paid', $this->invoice($c['company']));

        $this->assertSame(Company::STATUS_ACTIVE, $c['company']->fresh()->status);
        $this->assertCustomerGot($c, 'reactivated');
        $this->assertPlatformGot('paid_reactivated');
    }

    // ---- cancelling -------------------------------------------------------------------------

    public function test_cancelling_in_the_portal_confirms_once_to_both_sides(): void
    {
        $c = $this->stripeCompany();
        $end = now()->addMonths(3)->timestamp;
        // As the Customer Portal sends it on current API versions: cancel_at set.
        $sub = [
            'id' => 'sub_123', 'object' => 'subscription', 'customer' => $c['company']->stripe_id,
            'status' => 'active', 'metadata' => ['type' => 'default'],
            'cancel_at_period_end' => false, 'cancel_at' => $end,
            'items' => ['data' => [['id' => 'si_1', 'quantity' => 1, 'price' => ['id' => 'price_annual', 'product' => 'prod_kemp']]]],
        ];

        $this->webhook('customer.subscription.updated', $sub, ['cancel_at' => null]);
        // Stripe sends more updates for the same cancellation; one email is enough.
        $this->webhook('customer.subscription.updated', $sub, ['cancel_at' => null]);
        $this->webhook('customer.subscription.updated', $sub, ['metadata' => []]);

        $this->assertSame(Company::STATUS_ACTIVE, $c['company']->fresh()->status, 'cancelling does not cut access');
        Notification::assertSentToTimes($c['admin'], CompanyBillingNotice::class, 1);
        $this->assertCustomerGot($c, 'cancel_scheduled');
        $this->assertPlatformGot('cancel_scheduled');
        Notification::assertSentOnDemandTimes(PlatformAlert::class, 1);
    }

    public function test_the_end_of_a_subscription_tells_both_sides(): void
    {
        $c = $this->stripeCompany();

        $this->webhook('customer.subscription.deleted', ['object' => 'subscription', 'customer' => $c['company']->stripe_id]);

        $this->assertSame(Company::STATUS_CANCELLED, $c['company']->fresh()->status);
        $this->assertCustomerGot($c, 'ended');
        $this->assertPlatformGot('ended');
    }

    public function test_the_purge_tells_the_owner_after_the_company_is_gone(): void
    {
        $c = $this->stripeCompany(Company::STATUS_CANCELLED);
        $c['company']->forceFill(['cancelled_at' => now()->subDays(91)])->save();

        $this->artisan('emp:billing-sweep')->assertSuccessful();

        $this->assertNull(Company::find($c['company']->id));
        $this->assertPlatformGot('purged', fn ($n) => $n->details['company'] === 'Sunrise');
    }

    // ---- who it goes to ---------------------------------------------------------------------

    public function test_what_the_platform_owner_does_from_the_panel_is_not_mailed_back_to_them(): void
    {
        $c = $this->company();
        $owner = PlatformAdmin::where('email', 'owner@example.com')->first();

        $this->actingAs($owner, 'platform')
            ->post(route('platform.companies.suspend', $c['company']), ['reason' => 'Chargeback'])->assertRedirect();
        $this->actingAs($owner, 'platform')
            ->post(route('platform.companies.reactivate', $c['company']))->assertRedirect();

        // The customer still hears about both.
        Notification::assertSentTo($c['admin'], CompanyBillingNotice::class, fn ($n) => $n->kind === 'suspended');
        Notification::assertSentTo($c['admin'], CompanyBillingNotice::class, fn ($n) => $n->kind === 'reactivated');
        Notification::assertSentOnDemandTimes(PlatformAlert::class, 0);
    }

    public function test_platform_notify_email_overrides_the_admin_list(): void
    {
        config(['billing.platform_notify' => 'billing@example.com, alerts@example.com']);

        $this->assertSame(['billing@example.com', 'alerts@example.com'], app(BillingNotifier::class)->platformRecipients());
    }

    // ---- the mails themselves ------------------------------------------------------------------

    public function test_customer_emails_carry_the_companys_logo_with_kemp_in_the_footer(): void
    {
        $c = $this->stripeCompany();
        $c['company']->forceFill(['logo' => 'logos/sunrise.png'])->save();
        $company = $c['company']->fresh();

        $mails = [
            (new CompanyReady($company))->toMail($c['admin']),
            (new CompanyBillingNotice($company, 'payment_received'))->toMail($c['admin']),
        ];

        foreach ($mails as $mail) {
            $this->assertSame('Sunrise', $mail->viewData['brand']['name']);
            $this->assertStringEndsWith('logos/sunrise.png', $mail->viewData['brand']['logo']);
            $this->assertSame(config('app.name'), $mail->viewData['brand']['footer']);
            // Sent by KEMP, not by the customer to itself.
            $this->assertEmpty($mail->from);

            $html = (string) $mail->render();
            $this->assertStringContainsString('logos/sunrise.png', $html);
            $this->assertStringContainsString('© ' . date('Y') . ' ' . config('app.name'), $html);
        }

        // The KEMP owner's alerts stay KEMP-branded.
        $alert = (new PlatformAlert('renewal_paid', ['company_id' => $company->id, 'company' => 'Sunrise']))->toMail(new AnonymousNotifiable);
        $this->assertArrayNotHasKey('brand', $alert->viewData);
    }

    public function test_every_email_renders_in_english_and_spanish_with_no_missing_text(): void
    {
        $c = $this->stripeCompany();

        foreach (['en', 'es'] as $locale) {
            app()->setLocale($locale);

            foreach (CompanyBillingNotice::KINDS as $kind) {
                $mail = (new CompanyBillingNotice($c['company'], $kind, ['amount' => '$499.00', 'invoice_url' => 'https://x.test']))->toMail($c['admin']);
                $text = $mail->subject . ' ' . implode(' ', $mail->introLines) . ' ' . $mail->actionText . ' ' . implode(' ', $mail->outroLines);

                $this->assertStringNotContainsString('notifications.', $text, "{$locale}/{$kind}");
                $this->assertStringNotContainsString(':company', $text, "{$locale}/{$kind}");
            }

            foreach (PlatformAlert::KINDS as $kind) {
                $mail = (new PlatformAlert($kind, ['company_id' => $c['company']->id, 'company' => 'Sunrise', 'owner' => 'a@example.com']))->toMail(new AnonymousNotifiable);
                $text = $mail->subject . ' ' . implode(' ', $mail->introLines);

                $this->assertStringNotContainsString('notifications.', $text, "{$locale}/{$kind}");
                $this->assertStringContainsString('Sunrise', $text, "{$locale}/{$kind}");
            }
        }
    }
}
