<?php

namespace Tests\Feature\Saas;

use App\Models\Company;
use App\Models\Plan;
use App\Services\StripeGateway;
use Illuminate\Support\Facades\DB;
use Laravel\Cashier\Subscription;

/**
 * `emp:stripe-reset-test-ids`, run once when the test keys are swapped for
 * live ones: Stripe test-mode prices do not exist in live mode, so KEMP must
 * forget them and make new ones on the next purchase.
 */
class ResetStripeTestIdsTest extends SaasTestCase
{
    private FakeStripeGateway $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stripe = new FakeStripeGateway;
        $this->app->instance(StripeGateway::class, $this->stripe);
        config(['cashier.secret' => 'sk_live_fake']);
    }

    /** A company that paid in test mode: price, customer and a subscription row. */
    private function testModeSetup(): array
    {
        $tier = Plan::where('name', 'Tier 2')->firstOrFail();
        $tier->forceFill(['stripe_price_id' => 'price_test_tier2'])->save();

        $paid = $this->company('Northwind')['company'];
        $paid->forceFill([
            'stripe_id' => 'cus_test_1', 'pm_type' => 'visa', 'pm_last_four' => '4242',
            'plan_id' => $tier->id, 'seats' => 5, 'seat_price_cents' => 1800, 'paid_until' => now()->addYear(),
        ])->save();
        $sub = Subscription::create([
            'company_id' => $paid->id, 'type' => 'default', 'stripe_id' => 'sub_test_1',
            'stripe_status' => 'active', 'stripe_price' => 'price_test_tier2', 'quantity' => 5,
        ]);
        $sub->items()->create(['stripe_id' => 'si_test_1', 'stripe_product' => 'prod_test', 'stripe_price' => 'price_test_tier2', 'quantity' => 5]);

        $dealer = $this->company('Dealer')['company'];
        $dealer->forceFill(['custom_price_cents' => 2000, 'custom_stripe_price_id' => 'price_test_deal'])->save();

        return [$tier, $paid->fresh(), $dealer->fresh()];
    }

    public function test_it_forgets_plan_and_deal_prices_and_keeps_everything_else(): void
    {
        [$tier, $paid, $dealer] = $this->testModeSetup();

        $this->artisan('emp:stripe-reset-test-ids', ['--force' => true])->assertSuccessful();

        $this->assertNull($tier->fresh()->stripe_price_id);
        $this->assertSame(1800, $tier->fresh()->price_cents);
        $this->assertNull($dealer->fresh()->custom_stripe_price_id);
        $this->assertSame(2000, $dealer->fresh()->custom_price_cents);

        // Without --customers, customers and subscriptions are left alone.
        $this->assertSame('cus_test_1', $paid->fresh()->stripe_id);
        $this->assertSame(1, Subscription::count());
    }

    public function test_the_next_purchase_makes_a_new_price(): void
    {
        [$tier] = $this->testModeSetup();
        $this->artisan('emp:stripe-reset-test-ids', ['--force' => true])->assertSuccessful();

        $fresh = $this->company('Fresh')['company'];
        $id = app(\App\Services\PlanPricing::class)->priceIdFor($fresh, $tier->fresh());

        $this->assertNotSame('price_test_tier2', $id);
        $this->assertSame($id, $tier->fresh()->stripe_price_id);
    }

    public function test_customers_option_removes_test_customers_and_subscriptions_but_not_status(): void
    {
        [, $paid] = $this->testModeSetup();
        $until = $paid->paid_until->toDateString();

        $this->artisan('emp:stripe-reset-test-ids', ['--customers' => true, '--force' => true])
            ->expectsOutputToContain('Northwind')
            ->assertSuccessful();

        $paid->refresh();
        $this->assertNull($paid->stripe_id);
        $this->assertNull($paid->pm_last_four);
        $this->assertSame(0, Subscription::count());
        $this->assertSame(0, DB::table('subscription_items')->count());
        $this->assertSame(Company::STATUS_ACTIVE, $paid->status);
        $this->assertSame($until, $paid->paid_until->toDateString());
        $this->assertSame(5, $paid->seats);
    }

    public function test_dry_run_changes_nothing(): void
    {
        [$tier, $paid] = $this->testModeSetup();

        $this->artisan('emp:stripe-reset-test-ids', ['--customers' => true, '--dry-run' => true])
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();

        $this->assertSame('price_test_tier2', $tier->fresh()->stripe_price_id);
        $this->assertSame('cus_test_1', $paid->fresh()->stripe_id);
        $this->assertSame(1, Subscription::count());
    }

    public function test_declining_the_confirmation_changes_nothing(): void
    {
        [$tier] = $this->testModeSetup();

        $this->artisan('emp:stripe-reset-test-ids')
            ->expectsConfirmation('Forget these Stripe ids?', 'no')
            ->assertFailed();

        $this->assertSame('price_test_tier2', $tier->fresh()->stripe_price_id);
    }

    public function test_it_warns_when_still_on_test_keys(): void
    {
        $this->testModeSetup();
        config(['cashier.secret' => 'sk_test_fake']);

        $this->artisan('emp:stripe-reset-test-ids', ['--force' => true])
            ->expectsOutputToContain('still a test key')
            ->assertSuccessful();
    }

    public function test_nothing_to_reset_on_a_fresh_install(): void
    {
        $this->artisan('emp:stripe-reset-test-ids', ['--force' => true])
            ->expectsOutput('Nothing to reset.')
            ->assertSuccessful();
    }
}
