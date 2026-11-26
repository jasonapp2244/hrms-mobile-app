<?php

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\CrashReportController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\SignupController;
use App\Http\Controllers\AttendanceHistoryController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Http\Controllers\ChecklistController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\DesignationController;
use App\Http\Controllers\EmployeeAccountController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\EmployeeDocumentController;
use App\Http\Controllers\EmployeePortalController;
use App\Http\Controllers\HolidayController;
use App\Http\Controllers\LeaveApprovalController;
use App\Http\Controllers\LeaveBalanceController;
use App\Http\Controllers\LeaveController;
use App\Http\Controllers\LeaveRequestController;
use App\Http\Controllers\LeaveTypeController;
use App\Http\Controllers\Manager\AttendanceController as ManagerAttendanceController;
use App\Http\Controllers\Manager\DashboardController as ManagerDashboardController;
use App\Http\Controllers\Manager\ReportController as ManagerReportController;
use App\Http\Controllers\Manager\ScheduleController as ManagerScheduleController;
use App\Http\Controllers\Manager\TeamController as ManagerTeamController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OfficeController;
use App\Http\Controllers\PolicyController;
use App\Http\Controllers\PolicyRuleController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RegularisationController;
use App\Http\Controllers\RegularisationRequestController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReportSubscriptionController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\ShiftController;
use App\Http\Controllers\ShiftSwapAdminController;
use App\Http\Controllers\ShiftSwapController;
use App\Http\Controllers\TrustedDeviceController;
use App\Http\Controllers\QrDisplayController;
use App\Http\Controllers\QrDisplayScreenController;
use Illuminate\Support\Facades\Route;

// ---- Guest / Auth ----
Route::middleware('guest')->group(function () {
    Route::get('login', [LoginController::class, 'show'])->name('login');
    Route::post('login', [LoginController::class, 'login']);

    // Password reset. The broker enforces its own 60-second gap between links
    // for one address; these limiters are the other half — they stop one client
    // walking a list of addresses, which the per-address throttle does nothing
    // about. Names are Laravel's defaults because Password::reset and the mail
    // template both resolve them.
    Route::get('forgot-password', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('forgot-password', [PasswordResetController::class, 'email'])
        ->middleware('throttle:6,1')->name('password.email');
    Route::get('reset-password/{token}', [PasswordResetController::class, 'reset'])->name('password.reset');
    Route::post('reset-password', [PasswordResetController::class, 'update'])
        ->middleware('throttle:6,1')->name('password.update');

    // The second factor at sign-in (A1.7). Under 'guest' because nobody is
    // signed in yet — the password was accepted and then deliberately dropped,
    // so the only thing carrying the half-finished attempt is the session.
    // Throttled: without it the six digits are guessable at machine speed.
    Route::get('two-factor', [LoginController::class, 'challenge'])->name('two-factor.challenge');
    Route::post('two-factor', [LoginController::class, 'verify'])
        ->middleware('throttle:10,1')->name('two-factor.verify');
});
Route::post('logout', [LoginController::class, 'logout'])->middleware('auth')->name('logout');

// ---- SaaS: sign-up, billing, and the held-company page ----
// Self-service "Create company account" (no free trial: the company is
// created pending payment and the owner lands on Billing). Guest only. The
// limits are on the two POSTs — one mails a code to whatever address is
// typed, the other checks a code — never on the pages: a limiter on a GET
// locks somebody out for opening the form a few times.
Route::middleware('guest')->group(function () {
    Route::get('signup', [SignupController::class, 'show'])->name('signup');
    Route::post('signup', [SignupController::class, 'start'])->middleware('throttle:6,1')->name('signup.start');
    Route::get('signup/verify', [SignupController::class, 'showVerify'])->name('signup.verify');
    Route::post('signup/verify', [SignupController::class, 'verify'])->middleware('throttle:10,1')->name('signup.confirm');
});

// The app's one-time "Open web panel" link (signed, two minutes, single use).
Route::get('panel/enter', [SignupController::class, 'enter'])
    ->middleware(['signed', 'throttle:10,1'])->name('panel.enter');

// Where Stripe sends a payer back from the app. The phone opens the app on
// this verified link; a browser gets the page. Public: it decides nothing.
Route::get('app/billing/done', [BillingController::class, 'done'])->name('billing.done');

// The company admin's Billing page. Outside the admin|hr group so it stays
// reachable while the company is held (EnsureCompanyActive lets billing.* by).
Route::middleware(['auth', 'permission:manage-billing'])->prefix('billing')->name('billing.')->group(function () {
    Route::get('/', [BillingController::class, 'show'])->name('show');
    Route::post('subscribe', [BillingController::class, 'subscribe'])->name('subscribe');
    Route::post('pay', [BillingController::class, 'pay'])->name('pay');
    Route::post('portal', [BillingController::class, 'portal'])->name('portal');
    // Add employees / change plan: a confirm page with today's amount, then pay.
    Route::get('change', [BillingController::class, 'confirmChange'])->name('change');
    Route::post('change', [BillingController::class, 'change'])->middleware('throttle:10,1')->name('change.apply');
    Route::get('export', [BillingController::class, 'export'])->middleware('throttle:6,1')->name('export');
});

// What a held company's staff see instead of the dashboard.
Route::get('account-inactive', fn () => view('company.inactive', ['company' => auth()->user()?->company]))
    ->middleware('auth')->name('company.inactive');

// ---- The office QR screen (A4.21) ----
// No sign-in, by design: the tablet on the wall belongs to nobody. Both routes
// are signed links naming one screen, so they cannot be guessed, and revoking
// the screen stops them at the next poll. The poll is once a second from one
// device, so the limiter sits well above that and well below a loop.
Route::middleware('signed')->group(function () {
    Route::get('qr-display/{display}', [QrDisplayScreenController::class, 'show'])->name('qr-display.show');
    Route::get('qr-display/{display}/current', [QrDisplayScreenController::class, 'current'])
        ->middleware('throttle:180,1')->name('qr-display.current');
});

// Enrolling in two-factor, from an ordinary signed-in session.
Route::middleware('auth')->group(function () {
    Route::get('profile/two-factor', [TwoFactorController::class, 'show'])->name('two-factor.show');
    Route::post('profile/two-factor', [TwoFactorController::class, 'enable'])->name('two-factor.enable');
    Route::post('profile/two-factor/confirm', [TwoFactorController::class, 'confirm'])->name('two-factor.confirm');
    Route::post('profile/two-factor/recovery-codes', [TwoFactorController::class, 'regenerate'])->name('two-factor.regenerate');
    Route::delete('profile/two-factor', [TwoFactorController::class, 'disable'])->name('two-factor.disable');
});

Route::get('/', function () {
    if (auth()->check()) {
        return redirect()->route(auth()->user()->homeRoute());
    }
    return redirect()->route('login');
});

// ---- Public legal pages ----
// No auth, deliberately. Google Play requires a privacy policy and a data
// deletion route reachable without an account — a reviewer has no login, and
// neither does somebody who has left the company and wants their record removed.
// The company supplies its own name and HR address so the pages read as the
// employer's rather than the software's — it is the employer who answers a
// deletion request, not us. Null-safe throughout: a fresh install with no
// company set up must still serve both pages, because a Play reviewer may
// reach them before anyone has finished configuring anything.
Route::get('privacy', fn () => view('legal.privacy', [
    'company' => \App\Models\Company::query()->orderBy('id')->first(),
]))->name('legal.privacy');

Route::get('account-deletion', fn () => view('legal.deletion', [
    'company' => \App\Models\Company::query()->orderBy('id')->first(),
]))->name('legal.deletion');

// ---- Notifications (everyone who can sign in) ----
// Outside both the staff and employee groups on purpose: an approval alert
// reaches a manager in the portal and an HR user in the dashboard, and they
// should not need two different screens to read the same message. Every query
// is scoped to the signed-in user by the relation itself.
Route::middleware('auth')->group(function () {
    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('notifications/{id}', [NotificationController::class, 'show'])->name('notifications.show');
    Route::post('notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');

    // Own profile and own password. Here for the same reason as notifications:
    // this used to sit in the admin|hr group, which meant an employee or a
    // manager could not change their own password anywhere in the browser —
    // the one account action nobody should have to raise a ticket for. Every
    // action is scoped to auth()->user() inside the controller, so being
    // signed in is the whole authorisation.
    Route::get('profile', [ProfileController::class, 'index'])->name('profile.index');
    Route::put('profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('profile/password', [ProfileController::class, 'updatePassword'])->name('profile.password');
});

// ---- Employee self-service portal (employee + manager roles) ----
// A locked-down area: employees can check in/out and view their own attendance,
// and nothing else in the application. Managers hold this role too — their
// approval screens live here rather than in the admin app, and each one is
// additionally gated on approve-leave / view-team and scoped to their own team.
Route::middleware(['auth', 'role:employee|manager'])->prefix('employee')->name('employee.')->group(function () {
    Route::get('dashboard', [EmployeePortalController::class, 'dashboard'])->name('dashboard');
    // One-tap button check in/out (works on mobile or PC, any location).
    Route::post('check', [EmployeePortalController::class, 'check'])->name('check');
    // Break start/end (A4.15). Which one it is comes from the day's punches,
    // not from the client, so a stale page cannot open a second break.
    Route::post('break', [EmployeePortalController::class, 'break'])->name('break');

    // Own leave: balances, apply, withdraw. Every action is scoped to the
    // signed-in employee inside the controller, so no permission is needed —
    // holding the employee role is the authorisation.
    Route::middleware('module:leave')->group(function () {
        Route::get('leave', [LeaveRequestController::class, 'index'])->name('leave.index');
        Route::post('leave', [LeaveRequestController::class, 'store'])->name('leave.store');
        Route::post('leave/{leaveRequest}/cancel', [LeaveRequestController::class, 'cancel'])->name('leave.cancel');
    });

    // Own attendance corrections (A4.13). Raising one changes nothing by
    // itself; it asks HR to apply a correction. Scoped to the signed-in
    // employee in the controller, like the rest of the portal.
    Route::get('regularisations', [RegularisationRequestController::class, 'index'])->name('regularisations.index');
    Route::post('regularisations', [RegularisationRequestController::class, 'store'])->name('regularisations.store');
    Route::post('regularisations/{regularisation}/cancel', [RegularisationRequestController::class, 'cancel'])->name('regularisations.cancel');

    // Shift swaps. Requesting, accepting and withdrawing are open to any
    // employee — each action is scoped to the record in the controller, since
    // being named on a swap is what authorises acting on it.
    Route::prefix('swaps')->name('swaps.')->middleware('module:shifts')->group(function () {
        Route::get('/', [ShiftSwapController::class, 'index'])->name('index');
        Route::post('/', [ShiftSwapController::class, 'store'])->name('store');
        Route::post('{swap}/accept', [ShiftSwapController::class, 'accept'])->name('accept');
        Route::post('{swap}/decline', [ShiftSwapController::class, 'decline'])->name('decline');
        Route::post('{swap}/cancel', [ShiftSwapController::class, 'cancel'])->name('cancel');
        Route::post('{swap}/approve', [ShiftSwapController::class, 'approve'])->name('approve');
        Route::post('{swap}/reject', [ShiftSwapController::class, 'reject'])->name('reject');
    });

    // Line-manager approvals. Permission-gated *and* scoped to the manager's own
    // direct reports in the controller — the permission alone grants no access
    // to anyone else's request.
    Route::middleware('permission:approve-leave')->prefix('approvals')->name('approvals.')->group(function () {
        Route::get('/', [LeaveApprovalController::class, 'index'])->name('index');
        // The supporting file (B4.1) — a manager's own route rather than HR's,
        // which sits behind manage-leave inside the admin|hr group where a
        // manager holds neither.
        Route::get('{leaveRequest}/attachment', [LeaveApprovalController::class, 'attachment'])->name('attachment');
        Route::post('{leaveRequest}/approve', [LeaveApprovalController::class, 'approve'])->name('approve');
        Route::post('{leaveRequest}/reject', [LeaveApprovalController::class, 'reject'])->name('reject');
    });
});

// ---- Manager area (team leads) ----
// A first-class area of its own rather than more tabs on the employee portal.
// A manager is still an employee — they clock in and book leave through the
// portal above, and both role groups apply to them — but supervising a team is
// a different job from doing one, and it needs a dashboard rather than a pill.
//
// Deliberately NOT folded into the admin group below. That group is wrapped in
// `role:admin|hr`, which runs before any `permission:` middleware inside it, so
// a manager holding a matching permission would still be refused at the door.
// A parallel group is the only way the role can be reached at all.
//
// Gated twice: `role:manager` decides who is in the area, `permission:view-team`
// decides what the area is for — and the roles editor can withdraw the second
// without anybody having to remember which routes to unhook. Neither says
// *whose* team; that is ManagerScope, applied inside every controller, and it
// is what stops one manager reading another's staff.
Route::middleware(['auth', 'role:manager', 'permission:view-team'])
    ->prefix('manager')->name('manager.')->group(function () {
        Route::get('dashboard', [ManagerDashboardController::class, 'index'])->name('dashboard');

        Route::get('team', [ManagerTeamController::class, 'index'])->name('team.index');
        Route::get('team/{employee}', [ManagerTeamController::class, 'show'])->name('team.show');

        // 'logs' before nothing in particular, but kept above any future
        // attendance/{...} so it is never swallowed by a wildcard.
        Route::get('attendance/logs', [ManagerAttendanceController::class, 'logs'])->name('attendance.logs');
        Route::get('attendance', [ManagerAttendanceController::class, 'index'])->name('attendance.index');

        Route::get('schedule', [ManagerScheduleController::class, 'index'])->name('schedule.index');

        Route::get('reports/{type}', [ManagerReportController::class, 'show'])->name('reports.show');

        // The approvals inbox, in the manager shell.
        //
        // Read only. It is the *same* controller the portal route uses, and the
        // approve and reject writes stay on their existing portal endpoints —
        // one write path, already scoped to the manager's own reports and
        // already covered by LeaveApprovalTest. A second pair of POST routes
        // would be a second place for that scope check to be forgotten.
        Route::get('approvals', [LeaveApprovalController::class, 'index'])
            ->middleware('permission:approve-leave')->name('approvals.index');
    });

// ---- Staff dashboard (admin + HR only) ----
// Locked to staff roles so an employee-role account can never reach the admin
// app or any company-wide data, even where it shares a permission.
// `staff` = admin, HR, or a company's own role (App\Http\Middleware\EnsureStaff).
Route::middleware(['auth', 'staff'])->group(function () {

    Route::get('dashboard', [DashboardController::class, 'index'])
        ->middleware('permission:view-dashboard')->name('dashboard');
    // Which panels this person keeps (A8.5). Same gate as the dashboard: it
    // only ever writes the viewer's own preference.
    Route::post('dashboard/widgets', [DashboardController::class, 'widgets'])
        ->middleware('permission:view-dashboard')->name('dashboard.widgets');

    // Attendance module
    Route::prefix('attendance')->name('attendance.')->group(function () {
        Route::get('/', [AttendanceController::class, 'index'])->middleware('permission:view-attendance')->name('index');
        Route::get('logs', [AttendanceController::class, 'logs'])->middleware('permission:view-attendance')->name('logs');

        // Attendance history (A4.20). The register and one person's days inside
        // it — read-only, and on `view-attendance` for the same reason the log
        // is: it shows facts that are already on that screen, arranged the way
        // somebody asks about them. Export re-checks `export-reports` in the
        // controller rather than on the route, because both actions serve HTML
        // and a file from the same URL.
        //
        // Declared above nothing in particular today, but kept literal-first
        // by habit: the group gains a `{log}` wildcard the moment somebody adds
        // a GET for one, and `history` would be swallowed by it.
        Route::get('history', [AttendanceHistoryController::class, 'index'])->middleware('permission:view-attendance')->name('history');
        Route::get('history/{employee}', [AttendanceHistoryController::class, 'show'])->middleware('permission:view-attendance')->name('history.show');
        // The live board (A4.19). Same permission as the log — it shows the same
        // facts, one moment's worth rather than a history.
        Route::get('board', [AttendanceController::class, 'board'])->middleware('permission:view-attendance')->name('board');
        Route::get('report', [AttendanceController::class, 'report'])->middleware('permission:view-reports')->name('report');
        Route::get('report/pdf', [AttendanceController::class, 'exportPdf'])->middleware('permission:export-reports')->name('report.pdf');
        Route::get('report/excel', [AttendanceController::class, 'exportExcel'])->middleware('permission:export-reports')->name('report.excel');

        // Correcting the record (A4.12). Both gated on manage-attendance, not
        // view-attendance: an employee holds the latter for their own history
        // and must never be able to key in or strike out a punch.
        Route::middleware('permission:manage-attendance')->group(function () {
            Route::post('manual', [AttendanceController::class, 'storeManual'])->name('manual');
            Route::post('{log}/void', [AttendanceController::class, 'void'])->name('void');

            // Regularisation queue (A4.13). Same permission as keying a
            // correction in by hand, because approving one does exactly that.
            Route::get('regularisations', [RegularisationController::class, 'index'])->name('regularisations');
            Route::post('regularisations/{regularisation}/approve', [RegularisationController::class, 'approve'])->name('regularisations.approve');
            Route::post('regularisations/{regularisation}/reject', [RegularisationController::class, 'reject'])->name('regularisations.reject');

            // The office screens that show the check-in code (A4.21). Same
            // permission as correcting a punch: HR runs attendance, and putting
            // the code back up on a tablet is an attendance job, not an office
            // configuration one.
            Route::get('qr-screens', [QrDisplayController::class, 'index'])->name('qr-displays.index');
            Route::post('qr-screens', [QrDisplayController::class, 'store'])->name('qr-displays.store');
            // Pick an office, open its screen — reusing the one it has.
            Route::post('qr-screens/launch', [QrDisplayController::class, 'launch'])->name('qr-displays.launch');
            Route::post('qr-screens/{display}/revoke', [QrDisplayController::class, 'revoke'])->name('qr-displays.revoke');
        });
    });

    // HR Reporting — analytics variants (late / outliers / department)
    Route::prefix('reports')->name('reports.')->middleware('permission:view-reports')->group(function () {
        Route::get('late', [ReportController::class, 'late'])->name('late');
        Route::get('outliers', [ReportController::class, 'outliers'])->name('outliers');
        Route::get('overtime', [ReportController::class, 'overtime'])->name('overtime');
        Route::get('payroll', [ReportController::class, 'payroll'])->name('payroll');
        Route::get('leave', [ReportController::class, 'leave'])->name('leave');
        Route::get('department', [ReportController::class, 'department'])->name('department');
        Route::get('weekly', [ReportController::class, 'weekly'])->name('weekly');
        Route::get('custom', [ReportController::class, 'custom'])->name('custom');
    });

    // Scheduled report delivery (A7.12). Gated on export-reports rather than
    // view-reports: arranging for a report to be posted out every month is
    // exporting it, just on a timer.
    Route::prefix('reports/scheduled')->name('report-subscriptions.')
        ->middleware('permission:export-reports')->group(function () {
            Route::get('/', [ReportSubscriptionController::class, 'index'])->name('index');
            Route::post('/', [ReportSubscriptionController::class, 'store'])->name('store');
            Route::put('{subscription}', [ReportSubscriptionController::class, 'update'])->name('update');
            Route::delete('{subscription}', [ReportSubscriptionController::class, 'destroy'])->name('destroy');
            Route::post('{subscription}/send', [ReportSubscriptionController::class, 'send'])->name('send');
        });

    // Employees (+ bulk import)
    Route::get('employees/import', [EmployeeController::class, 'importForm'])->middleware('permission:import-employees')->name('employees.import');
    Route::get('employees/import/template', [EmployeeController::class, 'importTemplate'])->middleware('permission:import-employees')->name('employees.import.template');
    Route::post('employees/import', [EmployeeController::class, 'import'])->middleware('permission:import-employees')->name('employees.import.store');

    // Roster export (A3.11) and the reporting hierarchy (A3.10). Both declared
    // before the resource so 'export' and 'org-chart' are not swallowed by
    // employees/{employee}.
    Route::get('employees/export', [EmployeeController::class, 'export'])
        ->middleware('permission:manage-employees')->name('employees.export');
    Route::get('employees/org-chart', [EmployeeController::class, 'orgChart'])
        ->middleware('permission:manage-employees')->name('employees.org-chart');

    // Joining and leaving checklists (A3.12). Ticking "building access revoked"
    // is a claim somebody may later be asked to stand behind, so it sits with
    // whoever owns the employee record.
    Route::middleware('permission:manage-employees')->group(function () {
        Route::get('checklists', [ChecklistController::class, 'templates'])->name('checklists.templates');
        Route::post('checklists', [ChecklistController::class, 'storeTemplate'])->name('checklists.templates.store');
        Route::put('checklists/{template}', [ChecklistController::class, 'updateTemplate'])->name('checklists.templates.update');
        Route::delete('checklists/{template}', [ChecklistController::class, 'destroyTemplate'])->name('checklists.templates.destroy');

        Route::get('employees/{employee}/checklist', [ChecklistController::class, 'forEmployee'])->name('checklists.employee');
        Route::post('employees/{employee}/checklist', [ChecklistController::class, 'generate'])->name('checklists.generate');
        Route::post('employees/{employee}/checklist/{item}/toggle', [ChecklistController::class, 'toggle'])->name('checklists.toggle');
        Route::delete('employees/{employee}/checklist/{item}', [ChecklistController::class, 'destroyItem'])->name('checklists.items.destroy');

        // The phones staff are bound to, and the release that unsticks one
        // (B1.6). Here rather than under manage-settings on purpose: whoever
        // creates somebody's sign-in account is the person who answers "I have
        // a new phone", and making them ask an administrator for it is how the
        // whole policy ends up switched off.
        Route::get('devices', [TrustedDeviceController::class, 'index'])->name('devices.index');
        Route::post('devices/{trustedDevice}/release', [TrustedDeviceController::class, 'release'])->name('devices.release');
    });
    // The document vault (A3.8). Downloads stream through the controller rather
    // than sitting under public/ — these are contracts and passport scans.
    Route::middleware('permission:manage-employees')->group(function () {
        Route::get('employees/{employee}/documents', [EmployeeDocumentController::class, 'index'])->name('employees.documents.index');
        Route::post('employees/{employee}/documents', [EmployeeDocumentController::class, 'store'])->name('employees.documents.store');
        Route::get('employees/{employee}/documents/{document}', [EmployeeDocumentController::class, 'download'])->name('employees.documents.download');
        Route::delete('employees/{employee}/documents/{document}', [EmployeeDocumentController::class, 'destroy'])->name('employees.documents.destroy');
    });
    // Sign-in accounts for employees. `manage-employees` because onboarding is
    // HR's job; which roles they may actually grant is decided inside the
    // controller, where `manage-roles` gates the elevated ones.
    Route::middleware('permission:manage-employees')->group(function () {
        Route::post('employees/{employee}/account', [EmployeeAccountController::class, 'store'])->name('employees.account.store');
        Route::post('employees/{employee}/account/link', [EmployeeAccountController::class, 'link'])->name('employees.account.link');
        Route::post('employees/{employee}/account/password', [EmployeeAccountController::class, 'resetPassword'])->name('employees.account.password');
        Route::post('employees/{employee}/account/role', [EmployeeAccountController::class, 'updateRole'])->name('employees.account.role');
        Route::post('employees/{employee}/account/branches', [EmployeeAccountController::class, 'updateBranches'])->name('employees.account.branches');
        Route::post('employees/{employee}/account/toggle', [EmployeeAccountController::class, 'toggleActive'])->name('employees.account.toggle');
        // The welcome email with the one-time app sign-in code (A4.21).
        Route::post('employees/{employee}/account/invite', [EmployeeAccountController::class, 'invite'])->name('employees.account.invite');
    });

    Route::resource('employees', EmployeeController::class)->middleware('permission:manage-employees');

    // Departments / Designations
    Route::resource('departments', DepartmentController::class)->except(['create', 'show', 'edit'])->middleware('permission:manage-departments');
    Route::resource('designations', DesignationController::class)->except(['create', 'show', 'edit'])->middleware('permission:manage-designations');

    // Leave — company-wide register and the final approval step.
    Route::get('leave', [LeaveController::class, 'index'])
        ->middleware('permission:manage-leave')->name('leave.index');
    // The month view (A6.7). manage-leave only, despite approvers being the
    // other obvious audience: this whole group is already behind role:admin|hr,
    // so adding |approve-leave advertised access a manager can never actually
    // reach — they hold the permission but not the role. Managers see conflicts
    // flagged on the request itself, in the portal, which is where they work.
    Route::get('leave/calendar', [LeaveController::class, 'calendar'])
        ->middleware('permission:manage-leave')->name('leave.calendar');
    // The supporting file (B4.1). Same permission as the register it is read
    // from, and company-scoped in the controller because the route takes a
    // bound model.
    Route::get('leave/{leaveRequest}/attachment', [LeaveController::class, 'attachment'])
        ->middleware('permission:manage-leave')->name('leave.attachment');
    Route::middleware('permission:approve-leave')->group(function () {
        Route::post('leave/{leaveRequest}/approve', [LeaveController::class, 'approve'])->name('leave.approve');
        Route::post('leave/{leaveRequest}/reject', [LeaveController::class, 'reject'])->name('leave.reject');
    });

    // Leave — configuration (types, holidays) and balance administration.
    Route::middleware('permission:manage-leave')->group(function () {
        Route::resource('leave-types', LeaveTypeController::class)
            ->parameters(['leave-types' => 'leaveType'])
            ->except(['create', 'show', 'edit']);

        // The holiday calendar drives what leave costs and what counts as an
        // absence, so it sits with leave rather than under general settings.
        Route::resource('holidays', HolidayController::class)
            ->except(['create', 'show', 'edit']);

        Route::get('leave-balances', [LeaveBalanceController::class, 'index'])->name('leave-balances.index');
        Route::post('leave-balances/generate', [LeaveBalanceController::class, 'generate'])->name('leave-balances.generate');
        Route::put('leave-balances/{leaveBalance}', [LeaveBalanceController::class, 'update'])->name('leave-balances.update');
        Route::post('leave-balances/{leaveBalance}/recalculate', [LeaveBalanceController::class, 'recalculate'])->name('leave-balances.recalculate');
    });

    // Shifts & Schedule
    Route::middleware('permission:manage-shifts')->group(function () {
        Route::get('shifts/roster', [ShiftController::class, 'roster'])->name('shifts.roster');
        Route::post('shifts/roster', [ShiftController::class, 'saveRoster'])->name('shifts.roster.save');
        Route::post('shifts/roster/rotation', [ShiftController::class, 'generateRotation'])->name('shifts.roster.rotation');
        Route::post('shifts/roster/publish', [ShiftController::class, 'publishRoster'])->name('shifts.roster.publish');

        // Company-wide swap register. HR can sanction a swap between two people
        // whose managers differ, which a single manager cannot.
        Route::get('shift-swaps', [ShiftSwapAdminController::class, 'index'])->name('shift-swaps.index');
        Route::post('shift-swaps/{swap}/approve', [ShiftSwapAdminController::class, 'approve'])->name('shift-swaps.approve');
        Route::post('shift-swaps/{swap}/reject', [ShiftSwapAdminController::class, 'reject'])->name('shift-swaps.reject');
    });
    Route::resource('shifts', ShiftController::class)->only(['index', 'store', 'update', 'destroy'])->middleware('permission:manage-shifts');

    // Announcements (B5.5). HR and admin; not managers — see the seeder.
    // `publish` is a separate POST rather than a flag on the form, because it
    // is the irreversible half: it writes into everybody's notification table
    // and wakes every registered handset.
    Route::middleware('permission:manage-announcements')->group(function () {
        Route::resource('announcements', AnnouncementController::class)
            ->except(['create', 'show', 'edit']);
        Route::post('announcements/{announcement}/publish', [AnnouncementController::class, 'publish'])
            ->name('announcements.publish');
    });

    // Company / Offices (admin only — HR lacks these permissions)
    Route::middleware('permission:manage-company')->group(function () {
        Route::get('company', [CompanyController::class, 'index'])->name('company.index');
        Route::put('company', [CompanyController::class, 'update'])->name('company.update');
    });
    Route::middleware('permission:manage-offices')->group(function () {
        Route::resource('offices', OfficeController::class)->except(['create', 'show', 'edit']);
    });

    // Administration (admin only)
    Route::middleware('permission:manage-roles')->group(function () {
        Route::get('roles', [RoleController::class, 'index'])->name('roles.index');
        Route::put('roles/{role}', [RoleController::class, 'update'])->name('roles.update');
        Route::post('roles', [RoleController::class, 'store'])->name('roles.store');
        Route::delete('roles/{role}', [RoleController::class, 'destroy'])->name('roles.destroy');
    });
    Route::get('settings', [SettingsController::class, 'index'])->middleware('permission:manage-settings')->name('settings.index');

    // The working week and the attendance/security policies (A1.9, A2.8, A4.16),
    // and the security trail (A1.8). All admin-only: they decide how the system
    // treats everybody, and who tried to sign in as whom.
    Route::middleware('permission:manage-settings')->group(function () {
        Route::get('settings/policies', [PolicyController::class, 'edit'])->name('policies.edit');
        Route::put('settings/policies', [PolicyController::class, 'update'])->name('policies.update');

        // The conditional rule builder (A2.9, A6.6) — the part of the policy
        // screen that can say "except in the Croydon depot". Same gate as the
        // policies beside it, and no permission of its own: a rule decides who
        // the system speaks to about everybody's attendance, which is the
        // decision the rest of that screen already makes.
        Route::get('settings/rules', [PolicyRuleController::class, 'index'])->name('rules.index');
        Route::get('settings/rules/create', [PolicyRuleController::class, 'create'])->name('rules.create');
        Route::post('settings/rules', [PolicyRuleController::class, 'store'])->name('rules.store');
        Route::get('settings/rules/{rule}/edit', [PolicyRuleController::class, 'edit'])->name('rules.edit');
        Route::put('settings/rules/{rule}', [PolicyRuleController::class, 'update'])->name('rules.update');
        Route::post('settings/rules/{rule}/toggle', [PolicyRuleController::class, 'toggle'])->name('rules.toggle');
        Route::delete('settings/rules/{rule}', [PolicyRuleController::class, 'destroy'])->name('rules.destroy');
        Route::get('activity', [ActivityLogController::class, 'index'])->name('activity.index');

        // Crashes the mobile app did not survive (B6.5). Same audience as the
        // activity log: a stack trace describes the system's internals, not
        // anybody's attendance.
        Route::get('crashes', [CrashReportController::class, 'index'])->name('crashes.index');
        Route::delete('crashes', [CrashReportController::class, 'destroy'])->name('crashes.destroy');
    });
});

// ---- SaaS: Stripe webhook ----
// Cashier's own controller (it verifies the signature with
// STRIPE_WEBHOOK_SECRET and keeps the subscriptions table in step);
// App\Listeners\SyncCompanyFromStripe moves the company's status from the
// same event. Registered here rather than by Cashier so it sits outside CSRF.
// The signature is required even when the secret is missing (Cashier would
// then skip the check): see App\Http\Middleware\RequireStripeWebhookSignature.
Route::post('stripe/webhook', [\Laravel\Cashier\Http\Controllers\WebhookController::class, 'handleWebhook'])
    ->middleware(\App\Http\Middleware\RequireStripeWebhookSignature::class)
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class])
    ->name('cashier.webhook');

// ---- SaaS: verified app links ----
// What lets https://<this host>/app/billing/done open the KEMP app after a
// Stripe payment instead of a browser tab. Each file is served only once the
// matching value is configured; until then it is a plain 404, which phones
// treat as "no app link" and open the browser page.
Route::get('.well-known/assetlinks.json', function () {
    $fingerprints = array_filter(array_map('trim', explode(',', (string) config('billing.app_links.android_sha256'))));
    abort_if($fingerprints === [], 404);

    return response()->json([[
        'relation' => ['delegate_permission/common.handle_all_urls'],
        'target'   => [
            'namespace'                => 'android_app',
            'package_name'             => config('billing.app_links.android_package'),
            'sha256_cert_fingerprints' => array_values($fingerprints),
        ],
    ]]);
})->name('app-links.android');

Route::get('.well-known/apple-app-site-association', function () {
    $appId = config('billing.app_links.ios_app_id');
    abort_unless($appId, 404);

    return response()->json([
        'applinks' => ['details' => [['appIDs' => [$appId], 'components' => [['/' => '/app/billing/done*']]]]],
    ]);
})->name('app-links.ios');

// ---- SaaS: the platform owner's panel ----
// Its own guard (`platform`), so nothing here is reachable with a company
// login and no company screen is reachable with a platform one.
Route::prefix('platform')->name('platform.')->group(function () {
    // The controller counts failed passwords and codes per account itself
    // (5, then a pause); this is the ceiling per address on top. Not on the
    // GETs — opening the page is not an attempt.
    Route::middleware('guest:platform')->group(function () {
        Route::get('login', [\App\Http\Controllers\Platform\AuthController::class, 'showLogin'])->name('login');
        Route::post('login', [\App\Http\Controllers\Platform\AuthController::class, 'login'])->middleware('throttle:20,1')->name('login.attempt');
        Route::get('two-factor', [\App\Http\Controllers\Platform\AuthController::class, 'showTwoFactor'])->name('two-factor');
        Route::post('two-factor', [\App\Http\Controllers\Platform\AuthController::class, 'verifyTwoFactor'])->middleware('throttle:20,1')->name('two-factor.verify');
    });

    Route::middleware('auth:platform')->group(function () {
        Route::post('logout', [\App\Http\Controllers\Platform\AuthController::class, 'logout'])->name('logout');

        Route::get('/', fn () => redirect()->route('platform.companies.index'))->name('home');
        Route::get('companies', [\App\Http\Controllers\Platform\CompanyController::class, 'index'])->name('companies.index');
        Route::get('companies/create', [\App\Http\Controllers\Platform\CompanyController::class, 'create'])->name('companies.create');
        Route::post('companies', [\App\Http\Controllers\Platform\CompanyController::class, 'store'])->name('companies.store');
        Route::get('companies/{company}', [\App\Http\Controllers\Platform\CompanyController::class, 'show'])->name('companies.show');
        Route::post('companies/{company}/complimentary', [\App\Http\Controllers\Platform\CompanyController::class, 'complimentary'])->name('companies.complimentary');
        Route::post('companies/{company}/suspend', [\App\Http\Controllers\Platform\CompanyController::class, 'suspend'])->name('companies.suspend');
        Route::post('companies/{company}/reactivate', [\App\Http\Controllers\Platform\CompanyController::class, 'reactivate'])->name('companies.reactivate');
        Route::put('companies/{company}/modules', [\App\Http\Controllers\Platform\CompanyController::class, 'modules'])->name('companies.modules');
        Route::put('companies/{company}/deal', [\App\Http\Controllers\Platform\CompanyController::class, 'deal'])->name('companies.deal');
        Route::post('companies/{company}/payments', [\App\Http\Controllers\Platform\PaymentController::class, 'storeManual'])->name('companies.payments.store');

        // Plans (price per employee per year, employee limit) and every payment.
        Route::get('plans', [\App\Http\Controllers\Platform\PlanController::class, 'index'])->name('plans.index');
        Route::get('plans/create', [\App\Http\Controllers\Platform\PlanController::class, 'create'])->name('plans.create');
        Route::post('plans', [\App\Http\Controllers\Platform\PlanController::class, 'store'])->name('plans.store');
        Route::get('plans/{plan}/edit', [\App\Http\Controllers\Platform\PlanController::class, 'edit'])->name('plans.edit');
        Route::put('plans/{plan}', [\App\Http\Controllers\Platform\PlanController::class, 'update'])->name('plans.update');
        Route::get('payments', [\App\Http\Controllers\Platform\PaymentController::class, 'index'])->name('payments.index');
        Route::get('payments/export', [\App\Http\Controllers\Platform\PaymentController::class, 'export'])->name('payments.export');
        Route::post('companies/{company}/view-as', [\App\Http\Controllers\Platform\CompanyController::class, 'viewAs'])->name('companies.view-as');
        Route::post('view-as/stop', [\App\Http\Controllers\Platform\CompanyController::class, 'viewAsStop'])->name('view-as.stop');

        Route::get('roles', [\App\Http\Controllers\Platform\RoleController::class, 'index'])->name('roles.index');
        Route::put('roles/{role}', [\App\Http\Controllers\Platform\RoleController::class, 'update'])->name('roles.update');

        Route::get('security', [\App\Http\Controllers\Platform\SecurityController::class, 'index'])->name('security.index');
    });
});
