<?php

namespace Tests\Feature\Saas;

use App\Console\Commands\BillingSweep;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\User;
use App\Services\CompanyAccess;
use Laravel\Sanctum\Sanctum;

/**
 * One subscription status per company decides who gets in, on the web panel
 * and the API alike; CompanyAccess is the only thing that moves it, and the
 * sweep is the clock for what happens when nothing does.
 */
class CompanyAccessTest extends SaasTestCase
{
    public function test_an_active_company_works_everywhere(): void
    {
        $c = $this->company();

        $this->actingAs($c['admin'])->get(route('dashboard'))->assertOk();

        Sanctum::actingAs($c['staff']);
        $this->getJson('/api/v1/attendance/today')->assertOk();
    }

    public function test_a_past_due_company_still_works_during_grace(): void
    {
        $c = $this->company(status: Company::STATUS_PAST_DUE);

        $this->actingAs($c['admin'])->get(route('dashboard'))->assertOk();

        Sanctum::actingAs($c['staff']);
        $this->getJson('/api/v1/attendance/today')->assertOk();
    }

    /** @return array<string, array{0: string}> */
    public static function heldStatuses(): array
    {
        return [
            'pending payment' => [Company::STATUS_PENDING],
            'suspended'       => [Company::STATUS_SUSPENDED],
            'cancelled'       => [Company::STATUS_CANCELLED],
        ];
    }

    /** @dataProvider heldStatuses */
    public function test_a_held_companys_admin_is_sent_to_billing(string $status): void
    {
        $c = $this->company(status: $status);

        $this->actingAs($c['admin'])->get(route('dashboard'))->assertRedirect(route('billing.show'));
        $this->actingAs($c['admin'])->get(route('billing.show'))->assertOk()->assertSee('Billing');
    }

    /** @dataProvider heldStatuses */
    public function test_a_held_companys_staff_see_the_inactive_page(string $status): void
    {
        $c = $this->company(status: $status);

        $this->actingAs($c['hr'])->get(route('dashboard'))->assertRedirect(route('company.inactive'));
        $this->actingAs($c['hr'])->get(route('company.inactive'))->assertOk()->assertSee('Account inactive');
        $this->actingAs($c['hr'])->get(route('billing.show'))->assertForbidden();
    }

    /** @dataProvider heldStatuses */
    public function test_the_api_refuses_a_held_company_with_a_code_the_app_can_branch_on(string $status): void
    {
        $c = $this->company(status: $status);

        Sanctum::actingAs($c['staff']);
        $this->getJson('/api/v1/attendance/today')
            ->assertStatus(403)
            ->assertJson(['ok' => false, 'error' => 'company_inactive', 'can_pay' => false, 'status' => $status])
            ->assertJsonStructure(['message']);

        // Who am I, and the way out, still answer.
        $this->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('user.company.status', $status)
            ->assertJsonPath('user.company.access', false);
    }

    public function test_a_held_companys_admin_is_told_they_can_pay_and_reaches_billing(): void
    {
        $c = $this->company(status: Company::STATUS_SUSPENDED);

        Sanctum::actingAs($c['admin']);
        $this->getJson('/api/v1/attendance/today')->assertStatus(403)->assertJson(['can_pay' => true]);
        $this->getJson('/api/v1/billing')->assertOk()->assertJsonPath('billing.status', 'suspended');
    }

    public function test_one_companys_hold_does_not_touch_another(): void
    {
        $held = $this->company('Held', Company::STATUS_SUSPENDED);
        $fine = $this->company('Fine');

        Sanctum::actingAs($fine['staff']);
        $this->getJson('/api/v1/attendance/today')->assertOk();

        Sanctum::actingAs($held['staff']);
        $this->getJson('/api/v1/attendance/today')->assertStatus(403);
    }

    public function test_every_transition_is_recorded_with_its_reason(): void
    {
        $c = $this->company();
        $access = app(CompanyAccess::class);

        $access->markPastDue($c['company']);
        $access->suspend($c['company']->fresh(), 'Renewal not paid');
        $access->markPaid($c['company']->fresh(), now()->addYear());

        $company = $c['company']->fresh();
        $this->assertSame(Company::STATUS_ACTIVE, $company->status);
        $this->assertNull($company->past_due_since);
        $this->assertNull($company->suspended_reason);

        $this->assertSame(3, ActivityLog::where('company_id', $company->id)
            ->where('event', ActivityLog::COMPANY_STATUS_CHANGED)->count());
    }

    public function test_a_failed_card_does_not_turn_a_suspended_company_back_into_grace(): void
    {
        $c = $this->company(status: Company::STATUS_SUSPENDED);

        app(CompanyAccess::class)->markPastDue($c['company']);

        $this->assertSame(Company::STATUS_SUSPENDED, $c['company']->fresh()->status);
    }

    public function test_the_status_cannot_be_mass_assigned_from_a_form(): void
    {
        $c = $this->company(status: Company::STATUS_SUSPENDED);

        $c['company']->update(['status' => 'active', 'paid_until' => now()->addYears(5)]);

        $this->assertSame(Company::STATUS_SUSPENDED, $c['company']->fresh()->status);
    }

    // ---- the sweep ---------------------------------------------------------

    public function test_the_sweep_suspends_once_the_grace_week_is_over(): void
    {
        $late = $this->company('Late', Company::STATUS_PAST_DUE);
        $late['company']->forceFill(['past_due_since' => now()->subDays(BillingSweep::GRACE_DAYS + 1)])->save();

        $recent = $this->company('Recent', Company::STATUS_PAST_DUE);
        $recent['company']->forceFill(['past_due_since' => now()->subDays(2)])->save();

        $this->artisan('emp:billing-sweep')->assertSuccessful();

        $this->assertSame(Company::STATUS_SUSPENDED, $late['company']->fresh()->status);
        $this->assertSame(Company::STATUS_PAST_DUE, $recent['company']->fresh()->status);
    }

    public function test_the_sweep_ends_a_dated_complimentary_period_and_never_an_open_one(): void
    {
        $dated = $this->company('Dated', Company::STATUS_ACTIVE, Company::BILLING_COMPLIMENTARY);
        $dated['company']->forceFill(['paid_until' => now()->subDay()])->save();

        $forever = $this->company('Forever', Company::STATUS_ACTIVE, Company::BILLING_COMPLIMENTARY);

        $this->artisan('emp:billing-sweep')->assertSuccessful();

        $this->assertSame(Company::STATUS_SUSPENDED, $dated['company']->fresh()->status);
        $this->assertSame(Company::STATUS_ACTIVE, $forever['company']->fresh()->status);
    }

    public function test_the_sweep_puts_a_stripe_company_whose_year_ran_out_into_grace(): void
    {
        $c = $this->company();
        $c['company']->forceFill(['paid_until' => now()->subDays(2)])->save();

        $this->artisan('emp:billing-sweep')->assertSuccessful();

        $this->assertSame(Company::STATUS_PAST_DUE, $c['company']->fresh()->status);
    }

    public function test_the_sweep_removes_a_sign_up_that_never_paid(): void
    {
        $old = $this->company('Old', Company::STATUS_PENDING);
        $old['company']->forceFill(['created_at' => now()->subDays(BillingSweep::UNPAID_SIGNUP_DAYS + 1)])->save();

        $new = $this->company('New', Company::STATUS_PENDING);

        $this->artisan('emp:billing-sweep')->assertSuccessful();

        $this->assertNull(Company::find($old['company']->id));
        $this->assertFalse(User::where('email', 'old.admin@example.com')->exists());
        $this->assertNotNull(Company::find($new['company']->id));
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        $c = $this->company(status: Company::STATUS_PAST_DUE);
        $c['company']->forceFill(['past_due_since' => now()->subDays(30)])->save();

        $this->artisan('emp:billing-sweep', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(Company::STATUS_PAST_DUE, $c['company']->fresh()->status);
    }

    public function test_scheduled_work_skips_held_companies(): void
    {
        $held = $this->company('Held', Company::STATUS_SUSPENDED);
        $fine = $this->company('Fine');

        $ids = Company::query()->allowed()->pluck('id')->all();

        $this->assertContains($fine['company']->id, $ids);
        $this->assertNotContains($held['company']->id, $ids);
    }
}
