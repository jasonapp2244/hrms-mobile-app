<?php

namespace Tests\Feature\Saas;

use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Plan;
use App\Models\PlatformAdmin;
use App\Services\Billing;
use App\Services\StripeGateway;
use Illuminate\Http\UploadedFile;
use Laravel\Cashier\Subscription;
use RuntimeException;

/**
 * Tiered yearly plans priced per employee (client pricing, 2026-11-23): the
 * plans the platform owner edits, the paid employee limit, and adding
 * employees mid-year with one payment. Stripe is the fake gateway throughout.
 */
class PlansAndSeatsTest extends SaasTestCase
{
    private FakeStripeGateway $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stripe = new FakeStripeGateway;
        $this->app->instance(StripeGateway::class, $this->stripe);
        config(['cashier.secret' => 'sk_test_fake']);
    }

    private function tier(int $n): Plan
    {
        return Plan::where('name', "Tier {$n}")->firstOrFail();
    }

    private function owner(): PlatformAdmin
    {
        return PlatformAdmin::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'a-very-long-password']);
    }

    /** A paid-up company on $plan with $seats, and a live subscription Cashier can read. */
    private function subscribed(Plan $plan, int $seats, string $priceId = 'price_tier'): array
    {
        $c = $this->company();
        $plan->forceFill(['stripe_price_id' => $priceId])->save();
        $c['company']->forceFill([
            'stripe_id' => 'cus_' . $c['company']->id, 'plan_id' => $plan->id, 'seats' => $seats,
            'seat_price_cents' => $plan->price_cents, 'paid_until' => now()->addMonths(6),
        ])->save();

        $sub = Subscription::create([
            'company_id' => $c['company']->id, 'type' => 'default', 'stripe_id' => 'sub_' . $c['company']->id,
            'stripe_status' => 'active', 'stripe_price' => $priceId, 'quantity' => $seats,
        ]);
        $sub->items()->create(['stripe_id' => 'si_' . $c['company']->id, 'stripe_product' => 'prod_kemp', 'stripe_price' => $priceId, 'quantity' => $seats]);

        $c['company'] = $c['company']->fresh();

        return $c;
    }

    private function addEmployees(Company $company, int $n, string $status = 'active'): void
    {
        $start = Employee::where('company_id', $company->id)->count() + 1;

        for ($i = 0; $i < $n; $i++) {
            Employee::create([
                'company_id' => $company->id, 'employee_code' => 'X-' . ($start + $i),
                'first_name' => 'Extra' . ($start + $i), 'status' => $status,
            ]);
        }
    }

    // ---- the plans ------------------------------------------------------

    public function test_the_three_client_tiers_are_there_from_the_start(): void
    {
        $this->assertSame(
            [['Tier 1', 800, 25], ['Tier 2', 1800, 50], ['Tier 3', 2500, 100]],
            Plan::active()->get()->map(fn (Plan $p) => [$p->name, $p->price_cents, $p->max_employees])->all(),
        );
    }

    public function test_the_platform_owner_adds_edits_and_retires_plans_and_every_change_is_logged(): void
    {
        $owner = $this->owner();
        $tier1 = $this->tier(1);
        $tier1->forceFill(['stripe_price_id' => 'price_old'])->save();

        $this->actingAs($owner, 'platform')->get(route('platform.plans.index'))->assertOk()->assertSee('Tier 3')->assertSee('$25.00');
        $this->actingAs($owner, 'platform')->get(route('platform.plans.create'))->assertOk()->assertSee('Price per employee, per year');
        $this->actingAs($owner, 'platform')->get(route('platform.plans.edit', $tier1))->assertOk()->assertSee('value="8.00"', false);

        $this->actingAs($owner, 'platform')->post(route('platform.plans.store'), [
            'name' => 'Enterprise', 'price' => '30', 'currency' => 'USD', 'max_employees' => 250, 'is_active' => 1,
        ])->assertRedirect(route('platform.plans.index'));
        $this->assertDatabaseHas('plans', ['name' => 'Enterprise', 'price_cents' => 3000, 'max_employees' => 250]);

        // A new price: the old Stripe price is retired and forgotten.
        $this->actingAs($owner, 'platform')->put(route('platform.plans.update', $tier1), [
            'name' => 'Starter', 'price' => '9.50', 'currency' => 'USD', 'max_employees' => 30, 'is_active' => 1,
        ])->assertRedirect();
        $tier1->refresh();
        $this->assertSame(['Starter', 950, 30, null], [$tier1->name, $tier1->price_cents, $tier1->max_employees, $tier1->stripe_price_id]);
        $this->assertSame(['price_old'], $this->stripe->archived);

        // Retired: no longer offered.
        $this->actingAs($owner, 'platform')->put(route('platform.plans.update', $tier1), [
            'name' => 'Starter', 'price' => '9.50', 'currency' => 'USD', 'max_employees' => 30, 'is_active' => 0,
        ]);
        $this->assertFalse($tier1->fresh()->is_active);
        $this->assertNotContains('Starter', Plan::active()->pluck('name')->all());

        $log = ActivityLog::where('subject_type', Plan::class)->pluck('description')->implode(' | ');
        $this->assertStringContainsString('Created plan Enterprise', $log);
        $this->assertStringContainsString('Tier 1, $8.00, up to 25 → Starter, $9.50, up to 30', $log);
        $this->assertStringContainsString('retired', $log);
    }

    public function test_a_plan_price_below_stripes_minimum_is_refused(): void
    {
        $this->actingAs($this->owner(), 'platform')
            ->post(route('platform.plans.store'), ['name' => 'Cheap', 'price' => '0.10', 'currency' => 'USD', 'max_employees' => 5])
            ->assertSessionHasErrors('price');
    }

    public function test_company_people_cannot_reach_plans_or_payments(): void
    {
        $c = $this->company();

        foreach (['platform.plans.index', 'platform.payments.index', 'platform.payments.export'] as $route) {
            $this->actingAs($c['admin'])->get(route($route))->assertRedirect(route('platform.login'));
        }
    }

    // ---- the paid employee limit ---------------------------------------

    public function test_the_employee_over_the_paid_number_is_refused_and_an_inactive_one_is_not(): void
    {
        $c = $this->subscribed($this->tier(1), 2);   // fixture has 1 active employee

        $form = ['first_name' => 'Second', 'status' => 'active', 'work_mode' => 'office'];
        $this->actingAs($c['admin'])->post(route('employees.store'), $form)->assertSessionDoesntHaveErrors();

        $this->actingAs($c['admin'])->post(route('employees.store'), ['first_name' => 'Third'] + $form)
            ->assertSessionHasErrors(['status' => 'Your plan covers 2 active employees and all of them are in use. Add 1 more on the Billing page (one payment for the rest of your paid year), or set people who have left to inactive.']);
        $this->assertSame(2, Employee::where('company_id', $c['company']->id)->count());

        // Someone who has left does not take a seat.
        $this->actingAs($c['admin'])->post(route('employees.store'), ['first_name' => 'Gone', 'status' => 'inactive', 'work_mode' => 'office'])
            ->assertSessionDoesntHaveErrors();
    }

    public function test_setting_someone_back_to_active_needs_a_free_seat(): void
    {
        $c = $this->subscribed($this->tier(1), 1);
        $this->addEmployees($c['company'], 1, 'inactive');
        $left = Employee::where('company_id', $c['company']->id)->where('status', 'inactive')->first();

        $this->actingAs($c['admin'])->put(route('employees.update', $left), [
            'first_name' => $left->first_name, 'status' => 'active', 'work_mode' => 'office',
        ])->assertSessionHasErrors('status');
        $this->assertSame('inactive', $left->fresh()->status);

        // Editing somebody already active is never blocked, even at the limit.
        $this->actingAs($c['admin'])->put(route('employees.update', $c['employee']), [
            'first_name' => 'Renamed', 'status' => 'active', 'work_mode' => 'office',
        ])->assertSessionDoesntHaveErrors();
    }

    public function test_a_csv_import_bigger_than_the_free_seats_imports_nothing(): void
    {
        $c = $this->subscribed($this->tier(1), 2);

        $csv = "first_name,department\nAna,Ops\nBen,Ops\n";
        \App\Models\Department::create(['company_id' => $c['company']->id, 'name' => 'Ops']);
        $file = UploadedFile::fake()->createWithContent('staff.csv', $csv);

        $this->actingAs($c['admin'])->post(route('employees.import'), ['file' => $file])
            ->assertSessionHas('import_errors', fn ($errors) => str_contains(implode(' ', $errors), 'Your plan covers 2 active employees'));
        $this->assertSame(1, Employee::where('company_id', $c['company']->id)->count());
    }

    public function test_complimentary_and_earlier_flat_price_companies_have_no_limit(): void
    {
        $free = $this->company('Freebie', Company::STATUS_ACTIVE, Company::BILLING_COMPLIMENTARY)['company'];
        $free->forceFill(['seats' => 1])->save();
        $legacy = $this->company('Legacy')['company'];   // stripe, no seats bought

        $this->assertNull($free->fresh()->seatLimit());
        $this->assertNull($legacy->seatLimit());
        $this->addEmployees($legacy, 30);
        $this->assertNull(app(\App\Services\SeatGuard::class)->remaining($legacy));
    }

    // ---- buying and adding employees ------------------------------------

    public function test_the_billing_summary_offers_the_plans_and_shows_seats(): void
    {
        $c = $this->subscribed($this->tier(1), 20);
        $summary = app(Billing::class)->summary($c['company']);

        $this->assertSame(['Tier 1', 'Tier 2', 'Tier 3'], array_column($summary['plans'], 'name'));
        $this->assertSame(20, $summary['seats']);
        $this->assertSame(1, $summary['seats_used']);
        $this->assertSame(25, $summary['max_employees']);
        $this->assertSame('$160.00 / year', $summary['yearly_total']);
        $this->assertSame('$8.00 / employee / year', $summary['price']['display']);
        $this->assertTrue($summary['can_change']);
        $this->assertSame('Tier 2', $summary['next_plan']['name']);
    }

    public function test_a_purchase_must_fit_the_plan_and_cover_the_active_employees(): void
    {
        $c = $this->company(status: Company::STATUS_PENDING);
        $this->addEmployees($c['company'], 4);   // 5 active
        $billing = app(Billing::class);

        foreach ([[26, 'covers up to 25'], [3, 'You have 5 active employees'], [0, 'at least one']] as [$seats, $message]) {
            try {
                $billing->checkoutUrl($c['company'], $this->tier(1), $seats, 'https://ok', 'https://no');
                $this->fail("{$seats} seats should have been refused");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function test_adding_employees_charges_now_keeps_the_plan_and_raises_the_limit_at_once(): void
    {
        $c = $this->subscribed($this->tier(1), 20);

        $preview = app(Billing::class)->previewChange($c['company'], 25);
        $this->assertSame('$20.00', $preview['display']);
        $this->assertSame('$200.00 / year', $preview['yearly_display']);

        $result = app(Billing::class)->changeSeats($c['company'], 25);

        $this->assertTrue($result['paid']);
        $this->assertSame([['subscriptionId' => 'sub_' . $c['company']->id, 'itemId' => 'si_' . $c['company']->id,
            'priceId' => 'price_tier', 'quantity' => 25, 'chargeNow' => true]], $this->stripe->changes);
        $company = $c['company']->fresh();
        $this->assertSame([25, $this->tier(1)->id], [$company->seats, $company->plan_id]);
        $this->assertSame(25, $company->seatLimit());
    }

    public function test_adding_employees_past_the_plan_limit_is_refused(): void
    {
        $c = $this->subscribed($this->tier(1), 25);

        $this->expectExceptionMessage('This plan covers up to 25 employees');
        app(Billing::class)->changeSeats($c['company'], 26);
    }

    public function test_a_declined_card_changes_nothing(): void
    {
        $c = $this->subscribed($this->tier(1), 20);
        $this->stripe->chargeResult = ['paid' => false, 'invoice_url' => 'https://invoice.stripe.test/i'];

        $result = app(Billing::class)->changeSeats($c['company'], 24);

        $this->assertSame(['paid' => false, 'invoice_url' => 'https://invoice.stripe.test/i'], $result);
        $this->assertSame(20, $c['company']->fresh()->seats);
    }

    public function test_fewer_employees_charges_nothing_now(): void
    {
        $c = $this->subscribed($this->tier(1), 20);

        app(Billing::class)->changeSeats($c['company'], 10);

        $this->assertFalse($this->stripe->changes[0]['chargeNow']);
        $this->assertSame(10, $c['company']->fresh()->seats);
    }

    public function test_moving_to_the_next_tier_uses_that_tiers_current_price(): void
    {
        $c = $this->subscribed($this->tier(1), 25);

        app(Billing::class)->changeSeats($c['company'], 30, $this->tier(2));

        $this->assertSame('price_fake_1', $this->stripe->changes[0]['priceId']);
        $this->assertSame(['cents' => 1800, 'metadata' => ['plan_id' => $this->tier(2)->id]],
            array_intersect_key($this->stripe->created[0], ['cents' => 1, 'metadata' => 1]));
        $company = $c['company']->fresh();
        $this->assertSame([30, $this->tier(2)->id, 1800], [$company->seats, $company->plan_id, $company->seat_price_cents]);
    }

    public function test_a_custom_deal_sets_its_own_price_and_limit(): void
    {
        $owner = $this->owner();
        $c = $this->subscribed($this->tier(3), 100);

        $this->actingAs($owner, 'platform')->put(route('platform.companies.deal', $c['company']), [
            'plan_id' => $this->tier(3)->id, 'custom_price' => '20', 'custom_max_employees' => 150,
        ])->assertRedirect();

        $company = $c['company']->fresh();
        $this->assertSame([2000, 150], [$company->custom_price_cents, $company->custom_max_employees]);
        $this->assertSame([['id' => $this->tier(3)->id, 'name' => 'Tier 3', 'price_cents' => 2000, 'currency' => 'USD', 'max_employees' => 150, 'display' => '$20.00', 'custom' => true]],
            app(Billing::class)->plansFor($company));

        // Up to the deal's 150, not Tier 3's 100. Same plan, so the running
        // price is kept until a plan change.
        app(Billing::class)->changeSeats($company, 150);
        $this->assertSame(150, $company->fresh()->seats);

        $this->assertStringContainsString("Platform owner set the company's deal",
            ActivityLog::where('company_id', $company->id)->latest('id')->value('description'));
    }

    public function test_the_app_adds_employees_through_the_api(): void
    {
        $c = $this->subscribed($this->tier(1), 20);
        $token = $c['admin']->createToken('t')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/billing/preview?seats=22')
            ->assertOk()->assertJsonPath('preview.display', '$20.00');

        $this->withToken($token)->postJson('/api/v1/billing/seats', ['seats' => 22])
            ->assertOk()
            ->assertJsonPath('paid', true)
            ->assertJsonPath('billing.seats', 22)
            ->assertJsonPath('billing.seats_used', 1);

        $this->withToken($token)->postJson('/api/v1/billing/seats', ['seats' => 99])
            ->assertStatus(409)->assertJsonPath('error', 'billing_unavailable');

        // Staff cannot. (Fresh guards: the test keeps the first token's user.)
        $this->app['auth']->forgetGuards();
        $this->withToken($c['staff']->createToken('t')->plainTextToken)->postJson('/api/v1/billing/seats', ['seats' => 22])->assertForbidden();
    }

    /**
     * Seen on a phone 2026-11-27: a suspended company was still offered "Add
     * employees" and "Move to Tier 3". Paying cannot lift a suspension, so
     * nothing may be sold to it.
     */
    public function test_a_suspended_company_cannot_buy_employees_or_change_plan(): void
    {
        $c = $this->subscribed($this->tier(1), 20);
        app(\App\Services\CompanyAccess::class)->suspend($c['company'], 'Test');
        $company = $c['company']->fresh();

        $this->assertFalse(app(Billing::class)->summary($company)['can_change']);

        try {
            app(Billing::class)->changeSeats($company, 22);
            $this->fail('A suspended company was charged for more employees.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('suspended', $e->getMessage());
        }

        $this->assertSame([], $this->stripe->changes);
        $this->assertSame(20, $company->fresh()->seats);
    }

    public function test_the_web_billing_page_shows_plans_seats_and_the_confirm_step(): void
    {
        $c = $this->subscribed($this->tier(1), 20);

        $this->actingAs($c['admin'])->get(route('billing.show'))
            ->assertOk()->assertSee('Tier 1')->assertSee('active of')->assertSee('Add employees')->assertSee('Move to Tier 2');

        $this->actingAs($c['admin'])->get(route('billing.change', ['seats' => 24]))
            ->assertOk()->assertSee('Pay $20.00');

        $this->actingAs($c['admin'])->post(route('billing.change.apply'), ['seats' => 24])
            ->assertRedirect(route('billing.show'))->assertSessionHas('success');
        $this->assertSame(24, $c['company']->fresh()->seats);

        // An unpaid sign-up chooses a plan and a number.
        $p = $this->company('Pending', Company::STATUS_PENDING);
        $this->actingAs($p['admin'])->get(route('billing.show'))->assertOk()->assertSee('Choose a plan')->assertSee('How many employees?');
    }
}
