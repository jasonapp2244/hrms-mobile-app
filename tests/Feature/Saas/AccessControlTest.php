<?php

namespace Tests\Feature\Saas;

use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Office;
use App\Models\PlatformAdmin;
use App\Services\BranchScope;
use App\Support\Totp;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;

/**
 * Two layers: the platform owner sets each company's ceiling (modules), the
 * company builds roles and branch limits inside it. Plus the platform panel's
 * own door.
 */
class AccessControlTest extends SaasTestCase
{
    private function switchOff(Company $company, array $modules): void
    {
        $settings = $company->settings ?? [];
        $settings['modules_off'] = $modules;
        $company->forceFill(['settings' => $settings])->save();
    }

    // ---- modules ---------------------------------------------------------------

    public function test_a_module_switched_off_removes_its_permissions_from_every_role(): void
    {
        $c = $this->company();
        $this->assertTrue($c['hr']->can('manage-leave'));

        $this->switchOff($c['company'], ['leave']);
        $hr = $c['hr']->fresh();

        $this->assertFalse($hr->can('manage-leave'));
        $this->assertFalse($hr->can('approve-leave'));
        $this->assertTrue($hr->can('manage-employees'), 'a core permission is never switched off');

        $this->actingAs($hr)->get(route('leave.index'))->assertForbidden();
    }

    public function test_a_module_switched_off_closes_the_self_service_routes_too(): void
    {
        $c = $this->company();
        $this->switchOff($c['company'], ['leave']);

        Sanctum::actingAs($c['staff']->fresh());
        $this->getJson('/api/v1/leave/balances')->assertStatus(403)->assertJson(['error' => 'module_disabled', 'module' => 'leave']);
    }

    public function test_the_app_hears_about_a_module_switch_through_auth_me(): void
    {
        $c = $this->company();
        $this->switchOff($c['company'], ['leave', 'reports']);

        Sanctum::actingAs($c['hr']->fresh());
        $me = $this->getJson('/api/v1/auth/me')->assertOk();

        $this->assertNotContains('leave', $me->json('user.company.modules'));
        $this->assertContains('shifts', $me->json('user.company.modules'));
        $this->assertNotContains('manage-leave', $me->json('user.permissions'));
        $me->assertJsonPath('user.can.decide_leave', false);
    }

    public function test_switching_a_module_off_for_one_company_leaves_the_other_alone(): void
    {
        $a = $this->company('Alpha');
        $b = $this->company('Bravo');
        $this->switchOff($a['company'], ['leave']);

        $this->assertFalse($a['hr']->fresh()->can('manage-leave'));
        $this->assertTrue($b['hr']->fresh()->can('manage-leave'));
    }

    // ---- custom roles -------------------------------------------------------------

    public function test_a_company_builds_its_own_role_and_another_company_never_sees_it(): void
    {
        $a = $this->company('Alpha');
        $b = $this->company('Bravo');

        $this->actingAs($a['admin'])->post(route('roles.store'), [
            'label' => 'Ledger Keeper', 'permissions' => ['view-reports', 'export-reports'],
        ])->assertSessionHasNoErrors();

        $role = Role::where('label', 'Ledger Keeper')->firstOrFail();
        $this->assertSame($a['company']->id, (int) $role->company_id);
        $this->assertEqualsCanonicalizing(['view-reports', 'export-reports'], $role->permissions->pluck('name')->all());

        $this->actingAs($a['admin'])->get(route('roles.index'))->assertSee('Ledger Keeper');
        $this->flushSession();   // the "created" flash names the role
        $this->actingAs($b['admin'])->get(route('roles.index'))->assertDontSee('Ledger Keeper');
        $this->actingAs($b['admin'])->put(route('roles.update', $role), ['permissions' => []])->assertNotFound();
        $this->actingAs($b['admin'])->delete(route('roles.destroy', $role))->assertNotFound();
    }

    public function test_two_companies_may_each_have_a_role_with_the_same_name(): void
    {
        $a = $this->company('Alpha');
        $b = $this->company('Bravo');

        $this->actingAs($a['admin'])->post(route('roles.store'), ['label' => 'Supervisor'])->assertSessionHasNoErrors();
        $this->actingAs($b['admin'])->post(route('roles.store'), ['label' => 'Supervisor'])->assertSessionHasNoErrors();

        $this->assertSame(2, Role::where('label', 'Supervisor')->count());
    }

    public function test_a_custom_role_cannot_carry_a_permission_outside_the_ceiling(): void
    {
        $c = $this->company();
        $this->switchOff($c['company'], ['reports']);

        // A crafted form posting a switched-off permission.
        $this->actingAs($c['admin'])->post(route('roles.store'), [
            'label' => 'Sneaky', 'permissions' => ['export-reports', 'manage-employees'],
        ])->assertSessionHasNoErrors();

        $this->assertSame(['manage-employees'], Role::where('label', 'Sneaky')->firstOrFail()->permissions->pluck('name')->all());
    }

    public function test_a_custom_role_reaches_the_admin_dashboard_with_only_its_permissions(): void
    {
        $c = $this->company();

        $this->actingAs($c['admin'])->post(route('roles.store'), [
            'label' => 'Payroll Clerk', 'permissions' => ['view-dashboard', 'view-reports'],
        ]);
        $role = Role::where('label', 'Payroll Clerk')->firstOrFail();

        $clerk = $this->user('clerk@example.com', $c['company'], 'employee');
        $clerk->syncRoles([$role->name]);

        $this->actingAs($clerk)->get(route('reports.late'))->assertOk();
        $this->actingAs($clerk)->get(route('employees.index'))->assertForbidden();
    }

    public function test_a_custom_role_held_by_somebody_cannot_be_deleted(): void
    {
        $c = $this->company();
        $this->actingAs($c['admin'])->post(route('roles.store'), ['label' => 'Supervisor']);
        $role = Role::where('label', 'Supervisor')->firstOrFail();
        $c['staff']->assignRole($role->name);

        $this->actingAs($c['admin'])->delete(route('roles.destroy', $role))->assertSessionHas('error');
        $this->assertNotNull($role->fresh());
    }

    // ---- branch limits ------------------------------------------------------------

    public function test_a_branch_limited_hr_user_sees_only_their_branches(): void
    {
        $c = $this->company();
        $north = $c['office'];
        $south = Office::create(['company_id' => $c['company']->id, 'name' => 'South Branch']);

        $southEmployee = Employee::create([
            'company_id' => $c['company']->id, 'office_id' => $south->id, 'employee_code' => 'EMP-0099',
            'first_name' => 'Southern', 'last_name' => 'Worker', 'status' => 'active',
        ]);

        $type = LeaveType::create(['company_id' => $c['company']->id, 'name' => 'Annual', 'days_per_year' => 10]);
        LeaveRequest::create([
            'company_id' => $c['company']->id, 'employee_id' => $southEmployee->id, 'leave_type_id' => $type->id,
            'start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'days' => 1, 'status' => 'pending',
        ]);

        app(BranchScope::class)->set($c['hr'], [$north->id]);

        $this->actingAs($c['hr'])->get(route('employees.index'))->assertOk()->assertDontSee('Southern');
        $this->actingAs($c['hr'])->get(route('employees.show', $southEmployee))->assertForbidden();
        $this->actingAs($c['hr'])->get(route('leave.index'))->assertOk()->assertDontSee('Southern');

        // No limit = the whole company, as before.
        app(BranchScope::class)->set($c['hr'], []);
        $this->actingAs($c['hr'])->get(route('employees.index'))->assertOk()->assertSee('Southern');
    }

    public function test_an_admin_is_never_branch_limited_and_limits_ignore_other_companies_offices(): void
    {
        $a = $this->company('Alpha');
        $b = $this->company('Bravo');

        app(BranchScope::class)->set($a['admin'], [$a['office']->id]);
        $this->assertNull(app(BranchScope::class)->officeIds($a['admin']));

        app(BranchScope::class)->set($a['hr'], [$b['office']->id]);
        $this->assertNull(app(BranchScope::class)->officeIds($a['hr']), "another company's office is dropped");
    }

    public function test_the_admin_sets_branch_limits_from_the_employee_record(): void
    {
        $c = $this->company();
        $hrEmployee = Employee::create([
            'company_id' => $c['company']->id, 'office_id' => $c['office']->id, 'user_id' => $c['hr']->id,
            'employee_code' => 'EMP-0050', 'first_name' => 'Helen', 'status' => 'active',
        ]);

        $this->actingAs($c['admin'])
            ->post(route('employees.account.branches', $hrEmployee), ['offices' => [$c['office']->id]])
            ->assertSessionHas('success');

        $this->assertSame([$c['office']->id], app(BranchScope::class)->officeIds($c['hr']));

        $this->actingAs($c['hr'])
            ->post(route('employees.account.branches', $hrEmployee), ['offices' => []])
            ->assertForbidden();
    }

    // ---- the platform panel ----------------------------------------------------------

    public function test_the_platform_panel_needs_a_password_and_a_second_factor(): void
    {
        $admin = PlatformAdmin::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'a-very-long-password']);

        $this->get(route('platform.companies.index'))->assertRedirect(route('platform.login'));

        $this->post(route('platform.login.attempt'), ['email' => 'owner@example.com', 'password' => 'a-very-long-password'])
            ->assertRedirect(route('platform.two-factor'));

        // Not signed in on the password alone.
        $this->get(route('platform.companies.index'))->assertRedirect(route('platform.login'));

        $this->get(route('platform.two-factor'))->assertOk()->assertSee('Set up your authenticator');

        $secret = $admin->fresh()->two_factor_secret;
        $code = Totp::codeAt($secret, intdiv(time(), 30));

        $this->post(route('platform.two-factor.verify'), ['code' => $code])
            ->assertRedirect(route('platform.companies.index'));

        $this->get(route('platform.companies.index'))->assertOk();
        $this->assertNotNull($admin->fresh()->two_factor_confirmed_at);
    }

    public function test_a_second_factor_reset_mid_sign_in_asks_for_a_new_code_instead_of_failing(): void
    {
        // Found while enrolling for real: the authenticator was reset (emp:platform-admin)
        // while the owner sat on the code page, and the next submit was a 500.
        $admin = PlatformAdmin::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'a-very-long-password']);

        $this->post(route('platform.login.attempt'), ['email' => 'owner@example.com', 'password' => 'a-very-long-password']);
        $admin->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();

        $this->from(route('platform.two-factor'))
            ->post(route('platform.two-factor.verify'), ['code' => '123456'])
            ->assertRedirect(route('platform.two-factor'))
            ->assertSessionHasErrors('code');

        // Reloading the page shows a fresh QR code, and it works.
        $this->get(route('platform.two-factor'))->assertOk()->assertSee('Set up your authenticator');
        $secret = $admin->fresh()->two_factor_secret;
        $this->assertNotNull($secret);

        $this->post(route('platform.two-factor.verify'), ['code' => Totp::codeAt($secret, intdiv(time(), 30))])
            ->assertRedirect(route('platform.companies.index'));
    }

    public function test_a_company_login_cannot_open_the_platform_panel(): void
    {
        $c = $this->company();

        $this->actingAs($c['admin'])->get(route('platform.companies.index'))->assertRedirect(route('platform.login'));
    }

    public function test_the_platform_owner_suspends_grants_and_switches_modules(): void
    {
        $c = $this->company();
        $owner = PlatformAdmin::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'a-very-long-password']);

        $this->actingAs($owner, 'platform')->get(route('platform.companies.show', $c['company']))->assertOk()->assertSee('Sunrise');

        $this->actingAs($owner, 'platform')
            ->post(route('platform.companies.suspend', $c['company']), ['reason' => 'Chargeback'])->assertRedirect();
        $this->assertSame(Company::STATUS_SUSPENDED, $c['company']->fresh()->status);

        $this->actingAs($owner, 'platform')
            ->post(route('platform.companies.complimentary', $c['company']), [])->assertRedirect();
        $this->assertSame(Company::STATUS_ACTIVE, $c['company']->fresh()->status);
        $this->assertTrue($c['company']->fresh()->isComplimentary());

        $this->actingAs($owner, 'platform')
            ->put(route('platform.companies.modules', $c['company']), ['modules' => ['shifts', 'team']])->assertRedirect();
        $this->assertFalse($c['company']->fresh()->moduleEnabled('leave'));
        $this->assertTrue($c['company']->fresh()->moduleEnabled('shifts'));

        $this->actingAs($owner, 'platform')->get(route('platform.companies.index'))->assertOk()->assertSee('Sunrise');
        $this->actingAs($owner, 'platform')->get(route('platform.security.index'))->assertOk();
        $this->actingAs($owner, 'platform')->get(route('platform.roles.index'))->assertOk();
    }

    public function test_the_platform_owner_creates_a_company_with_its_owner(): void
    {
        $owner = PlatformAdmin::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'a-very-long-password']);

        $this->actingAs($owner, 'platform')->post(route('platform.companies.store'), [
            'company_name' => 'Big Account Inc', 'timezone' => 'America/New_York',
            'owner_name' => 'Daniel Brooks', 'owner_email' => 'daniel.brooks@example.com',
            'owner_password' => 'temporary-pass-1', 'access' => 'complimentary',
        ])->assertRedirect();

        $company = Company::where('name', 'Big Account Inc')->firstOrFail();
        $this->assertSame(Company::STATUS_ACTIVE, $company->status);
        $this->assertTrue($company->isComplimentary());
        $this->assertTrue($company->owner->hasRole('admin'));
    }
}
