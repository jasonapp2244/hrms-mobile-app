<?php

namespace Tests\Feature\Saas;

use App\Models\ActivityLog;
use App\Models\AttendanceLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PlatformAdmin;
use App\Models\User;
use App\Notifications\DataDeletionWarning;
use App\Services\CompanyAccess;
use App\Services\CompanyExport;
use App\Services\SetupChecklist;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;

/**
 * The last of the SaaS plan: the 90-day purge of a cancelled company (with its
 * warnings and export), the last-admin guard, the platform owner's read-only
 * view, the revenue summary and the setup checklist.
 */
class LifecycleExtrasTest extends SaasTestCase
{
    /** A cancelled company with a punch, a leave request, a custom role, a token, a logo. */
    private function cancelledCompany(int $daysAgo, string $name = 'Leaving'): array
    {
        $c = $this->company($name, Company::STATUS_CANCELLED);
        $c['company']->forceFill(['cancelled_at' => now()->subDays($daysAgo)])->save();

        AttendanceLog::create([
            'company_id' => $c['company']->id, 'employee_id' => $c['employee']->id, 'office_id' => $c['office']->id,
            'type' => 'in', 'status' => 'ontime', 'source' => 'button',
            'scanned_at' => now()->subDays(100), 'work_date' => now()->subDays(100)->toDateString(),
        ]);

        $type = LeaveType::create(['company_id' => $c['company']->id, 'name' => 'Annual', 'days_per_year' => 10]);
        LeaveRequest::create([
            'company_id' => $c['company']->id, 'employee_id' => $c['employee']->id, 'leave_type_id' => $type->id,
            'start_date' => '2026-01-05', 'end_date' => '2026-01-05', 'days' => 1, 'status' => 'approved',
        ]);

        $role = Role::create(['name' => "c{$c['company']->id}-clerk", 'guard_name' => 'web']);
        $role->forceFill(['company_id' => $c['company']->id, 'label' => 'Clerk'])->save();
        $c['staff']->assignRole($role->name);
        $c['staff']->createToken('phone');

        $path = UploadedFile::fake()->image('logo.png')->store('company-logos', 'public');
        $c['company']->forceFill(['logo' => $path])->save();

        return $c + ['logo' => $path, 'role' => $role];
    }

    // ---- the 90-day purge -----------------------------------------------------------

    public function test_a_company_cancelled_90_days_ago_is_deleted_completely(): void
    {
        Storage::fake('public');
        $gone = $this->cancelledCompany(91);
        $kept = $this->company('Staying');
        $id = $gone['company']->id;

        $this->artisan('emp:billing-sweep')->assertSuccessful();

        $this->assertNull(Company::find($id));
        $this->assertSame(0, User::where('company_id', $id)->count());
        $this->assertFalse(User::where('email', 'leaving.admin@example.com')->exists());
        $this->assertSame(0, Employee::where('company_id', $id)->count());
        $this->assertSame(0, AttendanceLog::withoutGlobalScopes()->where('company_id', $id)->count());
        $this->assertSame(0, LeaveRequest::where('company_id', $id)->count());
        $this->assertNull(Role::find($gone['role']->id));
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('personal_access_tokens')->count());
        $this->assertSame(0, ActivityLog::where('company_id', $id)->count());
        Storage::disk('public')->assertMissing($gone['logo']);

        // Another company is untouched.
        $this->assertNotNull(Company::find($kept['company']->id));
        $this->assertSame(1, Employee::where('company_id', $kept['company']->id)->count());

        // A tombstone on the platform's own trail, naming nobody.
        $this->assertTrue(ActivityLog::whereNull('company_id')->where('description', 'like', "%#{$id}%permanently deleted%")->exists());
    }

    public function test_nothing_is_deleted_before_the_90_days_or_in_a_dry_run(): void
    {
        Storage::fake('public');
        $early = $this->cancelledCompany(80, 'Early');
        $dry = $this->cancelledCompany(120, 'Dry');

        $this->artisan('emp:billing-sweep', ['--dry-run' => true])->assertSuccessful();
        $this->assertNotNull(Company::find($dry['company']->id));

        $this->artisan('emp:billing-sweep')->assertSuccessful();
        $this->assertNotNull(Company::find($early['company']->id));
        $this->assertNull(Company::find($dry['company']->id));
    }

    public function test_only_cancelled_companies_are_ever_purged(): void
    {
        Storage::fake('public');
        $suspended = $this->cancelledCompany(200, 'Suspended');
        $suspended['company']->forceFill(['status' => Company::STATUS_SUSPENDED])->save();

        $this->artisan('emp:billing-sweep')->assertSuccessful();

        $this->assertNotNull(Company::find($suspended['company']->id));
    }

    public function test_subscribing_again_before_the_purge_keeps_everything(): void
    {
        Storage::fake('public');
        $c = $this->cancelledCompany(70);

        app(CompanyAccess::class)->markPaid($c['company'], now()->addYear());
        $this->assertNull($c['company']->fresh()->cancelled_at);

        $this->travel(30)->days();
        $this->artisan('emp:billing-sweep')->assertSuccessful();

        $this->assertNotNull(Company::find($c['company']->id));
    }

    public function test_the_owner_and_admins_are_warned_on_day_60_and_83_once_each(): void
    {
        Notification::fake();
        Storage::fake('public');
        $c = $this->cancelledCompany(60);
        $secondAdmin = $this->user('second.admin@example.com', $c['company'], 'admin');

        $this->artisan('emp:billing-sweep')->assertSuccessful();
        $this->artisan('emp:billing-sweep')->assertSuccessful();

        Notification::assertSentToTimes($c['admin'], DataDeletionWarning::class, 1);
        Notification::assertSentToTimes($secondAdmin, DataDeletionWarning::class, 1);
        Notification::assertNotSentTo($c['staff'], DataDeletionWarning::class);
    }

    public function test_the_billing_page_says_when_the_data_goes_and_offers_the_export(): void
    {
        Storage::fake('public');
        $c = $this->cancelledCompany(10);

        $this->actingAs($c['admin'])->get(route('billing.show'))
            ->assertOk()
            ->assertSee('permanently deleted')
            ->assertSee(route('billing.export'), false);
    }

    public function test_the_export_holds_the_companys_records_and_nobody_elses(): void
    {
        Storage::fake('public');
        $c = $this->cancelledCompany(10);
        $this->company('Other');

        $zipPath = app(CompanyExport::class)->zip($c['company']);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath));

        $employees = $zip->getFromName('employees.csv');
        $this->assertStringContainsString('EMP-0001', $employees);
        $this->assertStringContainsString('Leaving', $employees);
        $this->assertStringNotContainsString('Other', $employees);
        $this->assertStringContainsString('ontime', $zip->getFromName('attendance.csv'));
        $this->assertStringContainsString('Annual', $zip->getFromName('leave.csv'));
        $zip->close();
        @unlink($zipPath);

        $this->actingAs($c['admin'])->get(route('billing.export'))->assertOk()->assertDownload();
        $this->actingAs($c['staff'])->get(route('billing.export'))->assertForbidden();
    }

    public function test_an_export_cell_cannot_run_as_a_spreadsheet_formula(): void
    {
        $c = $this->company();
        $c['employee']->update(['first_name' => '=HYPERLINK("http://evil")']);

        $zipPath = app(CompanyExport::class)->zip($c['company']);
        $zip = new \ZipArchive();
        $zip->open($zipPath);
        $this->assertStringContainsString("'=HYPERLINK", $zip->getFromName('employees.csv'));
        $zip->close();
        @unlink($zipPath);
    }

    // ---- last admin -------------------------------------------------------------------

    private function adminEmployee(array $c, User $user): Employee
    {
        return Employee::create([
            'company_id' => $c['company']->id, 'office_id' => $c['office']->id, 'user_id' => $user->id,
            'employee_code' => 'EMP-' . $user->id . '0', 'first_name' => 'Admin', 'status' => 'active',
        ]);
    }

    public function test_the_only_admin_cannot_be_demoted_or_switched_off(): void
    {
        $c = $this->company();
        $other = $this->user('other.admin@example.com', $c['company'], 'admin');
        $record = $this->adminEmployee($c, $c['admin']);

        // Two admins: demoting one is fine.
        $this->actingAs($other)->post(route('employees.account.role', $record), ['role' => 'hr'])
            ->assertSessionHas('success');

        // Now $other is the only admin, and cannot be demoted by the first (now HR, no manage-roles) or switched off.
        $otherRecord = $this->adminEmployee($c, $other);
        $c['admin']->syncRoles(['admin']);
        $c['admin']->update(['is_active' => false]);

        $this->actingAs($c['admin']->fresh())->post(route('employees.account.role', $otherRecord), ['role' => 'hr'])
            ->assertSessionHas('error', \App\Http\Controllers\EmployeeAccountController::LAST_ADMIN);
        $this->actingAs($c['admin']->fresh())->post(route('employees.account.toggle', $otherRecord))
            ->assertSessionHas('error', \App\Http\Controllers\EmployeeAccountController::LAST_ADMIN);

        $this->assertTrue($other->fresh()->hasRole('admin'));
        $this->assertTrue((bool) $other->fresh()->is_active);
    }

    // ---- the platform owner's read-only view -------------------------------------------

    private function owner(): PlatformAdmin
    {
        return PlatformAdmin::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'a-very-long-password']);
    }

    public function test_the_platform_owner_can_look_but_not_touch(): void
    {
        $c = $this->company('Northwind');
        $owner = $this->owner();

        $this->actingAs($owner, 'platform')
            ->post(route('platform.companies.view-as', $c['company']))
            ->assertRedirect(route('dashboard'));

        // A browser's next request runs on the default (web) guard; actingAs
        // above made the test harness default to the platform one.
        $this->app['auth']->shouldUse('web');

        $this->get(route('dashboard'))->assertOk()->assertSee('Read-only view of')->assertSee('Northwind');
        $this->get(route('employees.index'))->assertOk();

        // Any write is refused, whatever it is.
        $this->post(route('departments.store'), ['name' => 'Sneaky'])->assertForbidden();
        $this->put(route('company.update'), ['name' => 'Renamed'])->assertForbidden();
        $this->get(route('billing.export'))->assertForbidden();
        $this->assertDatabaseMissing('departments', ['name' => 'Sneaky']);

        // Recorded where the customer can see it, and not as the customer signing in.
        $this->assertTrue(ActivityLog::where('company_id', $c['company']->id)
            ->where('description', 'like', '%owner@example.com opened a read-only view%')->exists());
        $this->assertSame(1, ActivityLog::where('company_id', $c['company']->id)->where('event', ActivityLog::LOGIN)->count());

        $this->post(route('platform.view-as.stop'))->assertRedirect(route('platform.companies.show', $c['company']));
        $this->assertGuest('web');
        $this->get(route('platform.companies.index'))->assertOk();
    }

    public function test_signing_out_of_the_platform_ends_the_view(): void
    {
        $c = $this->company();
        $owner = $this->owner();

        $this->actingAs($owner, 'platform')->post(route('platform.companies.view-as', $c['company']));
        auth('platform')->logout();
        $this->app['auth']->shouldUse('web');

        $this->get(route('dashboard'))->assertRedirect(route('platform.login'));
        $this->assertGuest('web');
    }

    public function test_a_company_admin_cannot_start_a_view_as(): void
    {
        $c = $this->company();

        $this->actingAs($c['admin'])->post(route('platform.companies.view-as', $c['company']))
            ->assertRedirect(route('platform.login'));
    }

    // ---- revenue and the checklist -----------------------------------------------------

    public function test_the_platform_index_shows_the_headline_numbers(): void
    {
        $this->company('Paying');
        $late = $this->company('Late', Company::STATUS_PAST_DUE);
        $this->company('Free', Company::STATUS_ACTIVE, Company::BILLING_COMPLIMENTARY);

        $revenue = $this->actingAs($this->owner(), 'platform')
            ->get(route('platform.companies.index'))->assertOk()->assertSee('Paying companies')
            ->viewData('revenue');

        $this->assertSame(2, $revenue['paying']);
        $this->assertSame(1, $revenue['past_due']);
        $this->assertSame(1, $revenue['complimentary']);
        $this->assertNotNull($late);
    }

    public function test_the_setup_checklist_follows_what_the_company_has_done(): void
    {
        $c = $this->company();
        $steps = fn () => collect(app(SetupChecklist::class)->for($c['company']->fresh()))->pluck('done', 'key');

        $this->assertTrue($steps()['employees']);
        $this->assertTrue($steps()['staff'], 'the fixture already has an HR user');
        $this->assertFalse($steps()['app']);
        $this->assertFalse($steps()['logo']);

        $c['staff']->createToken('phone');
        $this->assertTrue($steps()['app']);

        $this->actingAs($c['admin'])->get(route('dashboard'))->assertOk()->assertSee('started');
        $this->actingAs($c['hr'])->get(route('dashboard'))->assertOk()->assertDontSee('Get Sunrise started');

        Sanctum::actingAs($c['admin']);
        $this->getJson('/api/v1/billing')->assertOk()->assertJsonCount(5, 'billing.checklist');
    }
}
