<?php

namespace Tests\Feature\Saas;

use App\Mail\ScheduledReportMail;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Office;
use App\Models\ReportSubscription;
use App\Notifications\LeaveRequestDecided;
use App\Notifications\SignupCode;
use App\Services\BranchScope;
use App\Services\ReportService;
use App\Support\MailBrand;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * The last two pieces of SaaS 4b and 4: a branch-limited HR user's reports,
 * exports, dashboard and scheduled reports cover their branches only; and a
 * company's mail goes out in the company's name, with its logo.
 */
class BrandingAndBranchReportsTest extends SaasTestCase
{
    /** A company with a second branch holding one more employee, and HR limited to the first. */
    private function twoBranches(): array
    {
        $c = $this->company();
        $south = Office::create(['company_id' => $c['company']->id, 'name' => 'South Branch']);

        Employee::create([
            'company_id' => $c['company']->id, 'office_id' => $south->id, 'employee_code' => 'EMP-0099',
            'first_name' => 'Southern', 'last_name' => 'Worker', 'status' => 'active',
        ]);

        app(BranchScope::class)->set($c['hr'], [$c['office']->id]);

        return $c + ['south' => $south];
    }

    private function employeesTile(array $report): int
    {
        return (int) collect($report['tiles'])->firstWhere('label', 'Employees')['value'];
    }

    // ---- reports ---------------------------------------------------------------

    public function test_a_branch_limited_report_counts_only_those_branches(): void
    {
        $c = $this->twoBranches();

        $hrReport = $this->actingAs($c['hr'])->get(route('reports.department'))->assertOk()->viewData('rows');
        $hrTiles = $this->actingAs($c['hr'])->get(route('reports.department'))->viewData('tiles');
        $adminTiles = $this->actingAs($c['admin'])->get(route('reports.department'))->viewData('tiles');

        $this->assertNotNull($hrReport);
        $this->assertSame(1, $this->employeesTile(['tiles' => $hrTiles]));
        $this->assertSame(2, $this->employeesTile(['tiles' => $adminTiles]), 'an admin is never limited');
    }

    public function test_the_office_picker_lists_only_the_users_branches(): void
    {
        $c = $this->twoBranches();

        $offices = $this->actingAs($c['hr'])->get(route('reports.department'))->viewData('offices');

        $this->assertSame([$c['office']->id], $offices->pluck('id')->all());
    }

    public function test_asking_for_another_branch_is_refused_not_emptied(): void
    {
        $c = $this->twoBranches();

        $this->actingAs($c['hr'])
            ->get(route('reports.department', ['office_id' => $c['south']->id]))
            ->assertForbidden();
    }

    public function test_the_excel_export_follows_the_same_limit(): void
    {
        $c = $this->twoBranches();
        $c['hr']->givePermissionTo('export-reports');

        $this->actingAs($c['hr'])
            ->get(route('reports.department', ['export' => 'excel']))
            ->assertOk()
            ->assertDownload();

        // The rows behind the export are the same rows the screen used.
        $report = app(ReportService::class)
            ->forOffices([$c['office']->id])
            ->department($c['company']->id, now()->startOfMonth()->toDateString(), now()->toDateString());

        $this->assertSame(1, $this->employeesTile($report));
    }

    public function test_a_limit_does_not_leak_into_the_next_report(): void
    {
        $c = $this->twoBranches();
        $service = app(ReportService::class);
        $from = now()->startOfMonth()->toDateString();
        $to = now()->toDateString();

        $service->forOffices([$c['office']->id])->department($c['company']->id, $from, $to);

        $this->assertSame(2, $this->employeesTile($service->department($c['company']->id, $from, $to)));
    }

    public function test_a_scheduled_report_covers_what_its_creator_may_see(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $c = $this->twoBranches();

        $subscription = ReportSubscription::create([
            'company_id' => $c['company']->id, 'report_type' => 'department', 'frequency' => 'monthly',
            'format' => 'pdf', 'recipients' => ['hr.inbox@example.com'], 'is_active' => true,
            'created_by_user_id' => $c['hr']->id,
        ]);

        $this->artisan('reports:send', ['--subscription' => $subscription->id])->assertSuccessful();

        \Illuminate\Support\Facades\Mail::assertQueued(ScheduledReportMail::class, function (ScheduledReportMail $mail) {
            return (int) collect($mail->tiles)->firstWhere('label', 'Employees')['value'] === 1;
        });
    }

    public function test_the_dashboard_counts_only_the_users_branches(): void
    {
        $c = $this->twoBranches();

        $hr = $this->actingAs($c['hr'])->get(route('dashboard'))->assertOk()->viewData('stats');
        $admin = $this->actingAs($c['admin'])->get(route('dashboard'))->assertOk()->viewData('stats');

        $this->assertSame(1, $hr['employees']);
        $this->assertSame(2, $admin['employees']);
    }

    // ---- mail branding -----------------------------------------------------------

    private function decidedLeave(array $c): LeaveRequest
    {
        $type = LeaveType::create(['company_id' => $c['company']->id, 'name' => 'Annual', 'days_per_year' => 10]);

        return LeaveRequest::create([
            'company_id' => $c['company']->id, 'employee_id' => $c['employee']->id, 'leave_type_id' => $type->id,
            'start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'days' => 1, 'status' => 'approved',
        ]);
    }

    public function test_company_mail_goes_out_in_the_companys_name(): void
    {
        $c = $this->company('Northwind');
        $mail = (new LeaveRequestDecided($this->decidedLeave($c), 'approved'))->toMail($c['staff']);

        $this->assertSame([config('mail.from.address'), 'Northwind'], $mail->from);

        $html = (string) $mail->render();
        $this->assertStringContainsString('Northwind', $html);
    }

    public function test_the_company_logo_is_in_the_header_when_there_is_one(): void
    {
        Storage::fake('public');
        $c = $this->company('Northwind');
        $path = UploadedFile::fake()->image('logo.png', 200, 60)->store('company-logos', 'public');
        $c['company']->update(['logo' => $path]);

        $mail = (new LeaveRequestDecided($this->decidedLeave($c), 'approved'))->toMail($c['staff']->fresh());

        $this->assertStringContainsString(Storage::disk('public')->url($path), (string) $mail->render());
        $this->assertStringStartsWith('data:image/', MailBrand::logoDataUri($c['company']->fresh()));
    }

    public function test_kemps_own_mail_keeps_kemps_name(): void
    {
        $mail = (new SignupCode('123456', 'Olivia', 'Northwind', 15))
            ->toMail(new \Illuminate\Notifications\AnonymousNotifiable());

        $this->assertSame([], $mail->from, 'no company: the default sender, which is KEMP');
        $this->assertStringContainsString(config('app.name'), (string) $mail->render());
    }

    public function test_the_company_logo_upload_is_saved_and_shown_in_the_panel(): void
    {
        Storage::fake('public');
        $c = $this->company('Northwind');

        $this->actingAs($c['admin'])->put(route('company.update'), [
            'name' => 'Northwind', 'timezone' => 'America/New_York', 'currency' => 'USD',
            'logo_file' => UploadedFile::fake()->image('logo.png', 200, 60),
        ])->assertSessionHasNoErrors();

        $logo = $c['company']->fresh()->logo;
        $this->assertNotNull($logo);
        Storage::disk('public')->assertExists($logo);

        // A fresh user: the one above still holds the company it loaded before the upload.
        $this->actingAs($c['admin']->fresh())->get(route('dashboard'))->assertSee(Storage::disk('public')->url($logo), false);
    }
}
