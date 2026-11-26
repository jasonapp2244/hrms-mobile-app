<?php

use App\Http\Controllers\Api\AppStatusController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BillingController;
use App\Http\Controllers\Api\SignupController;
use App\Http\Controllers\Api\CrashReportController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\DirectoryController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\HrEmployeeController;
use App\Http\Controllers\Api\HrLeaveController;
use App\Http\Controllers\Api\LeaveApprovalController;
use App\Http\Controllers\Api\LeaveController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\RegularisationController;
use App\Http\Controllers\Api\ScheduleController;
use App\Http\Controllers\Api\TeamController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1
|--------------------------------------------------------------------------
|
| The mobile app's entry point. Prefixed 'api/v1' in bootstrap/app.php rather
| than the default 'api': an app already installed on someone's phone cannot be
| forced to upgrade, so v2 has to be able to run alongside v1 rather than
| replacing it under the same URLs.
|
| Every response carries `ok`. Errors carry `error` and `message` on top of it,
| built centrally in bootstrap/app.php so a client parses one shape.
|
*/

Route::get('ping', fn () => response()->json([
    'ok'      => true,
    'service' => config('app.name'),
    'version' => 'v1',
    'time'    => now()->toIso8601String(),
]))->name('api.ping');

// Whether this build may carry on (B6.6). Unauthenticated by necessity: it is
// the one question the app asks before it knows anything, and during a
// maintenance window it is the only endpoint that can explain why everything
// else is refusing. Left on the general limiter — it is a cheap read, and one
// call per launch and per resume is not a shape worth constraining further.
Route::get('app/status', [AppStatusController::class, 'show'])->name('api.app.status');

// Crashes the app did not survive (B6.5), delivered on the next launch.
// Unauthenticated for the same reason as the gate above, and a stronger one:
// the crash worth having is the one that stops the app opening, and an endpoint
// behind auth:sanctum would collect every crash except that one. The controller
// reads a token when the request carries one. Its own limiter, because it is a
// public write.
Route::post('app/crashes', [CrashReportController::class, 'store'])
    ->middleware('throttle:crash')
    ->name('api.app.crashes');

// Login is throttled harder than the rest: it is the one endpoint where
// guessing is the attack, and it is reachable without a token. The named
// limiters are defined in AppServiceProvider, where the reasoning for each
// one lives next to its numbers rather than as a bare 5,1 here.
Route::post('auth/login', [AuthController::class, 'login'])
    ->middleware('throttle:login')
    ->name('api.auth.login');

// Unauthenticated by necessity — somebody who could authenticate would not need
// it. Shares the login limiter for that reason: it is the other door into the
// same account, and leaving it on the general ceiling would make it the cheaper
// one to hammer.
Route::post('auth/forgot-password', [AuthController::class, 'forgotPassword'])
    ->middleware('throttle:login')
    ->name('api.auth.forgot-password');

// Signing a phone in with the one-time code from the welcome email (A4.21).
// It stands in for a password, so it shares the login limiter.
Route::post('auth/activate', [AuthController::class, 'activate'])
    ->middleware('throttle:login')
    ->name('api.auth.activate');

// SaaS: "Create company account" from the app. No free trial — the company is
// created pending payment, and the token it returns reaches /auth/me, sign-out
// and billing until Stripe confirms the first payment. On the login limiter:
// it mails a code to whatever address is typed.
Route::post('signup', [SignupController::class, 'start'])
    ->middleware('throttle:login')->name('api.signup.start');
Route::post('signup/confirm', [SignupController::class, 'confirm'])
    ->middleware('throttle:login')->name('api.signup.confirm');

Route::middleware('auth:sanctum')->group(function () {
    // SaaS billing, company admins only (manage-billing). Each POST answers with
    // a Stripe-hosted URL for the app to open; nothing here takes a card.
    Route::middleware('permission:manage-billing')->prefix('billing')->name('api.billing.')->group(function () {
        Route::get('/', [BillingController::class, 'show'])->name('show');
        Route::post('checkout', [BillingController::class, 'checkout'])->middleware('throttle:write')->name('checkout');
        Route::post('pay', [BillingController::class, 'pay'])->middleware('throttle:write')->name('pay');
        Route::post('portal', [BillingController::class, 'portal'])->middleware('throttle:write')->name('portal');
        // Add employees / change plan: what it costs today, then do it.
        Route::get('preview', [BillingController::class, 'preview'])->name('preview');
        Route::post('seats', [BillingController::class, 'seats'])->middleware('throttle:write')->name('seats');
    });

    // "Open web panel": a two-minute, single-use sign-in link for the browser.
    Route::post('auth/panel-link', [SignupController::class, 'panelLink'])
        ->middleware('throttle:write')->name('api.auth.panel-link');

    Route::get('auth/me', [AuthController::class, 'me'])->name('api.auth.me');
    Route::post('auth/logout', [AuthController::class, 'logout'])->name('api.auth.logout');
    Route::post('auth/logout-all', [AuthController::class, 'logoutAll'])->name('api.auth.logout-all');
    Route::get('auth/devices', [AuthController::class, 'devices'])->name('api.auth.devices');

    // The notification history (B5.6). Not gated on an employee record, unlike
    // almost everything below: a notification is addressed to a *user*, and an
    // HR account with no employee row still receives document-expiry warnings.
    Route::get('notifications', [NotificationController::class, 'index'])
        ->name('api.notifications.index');
    Route::post('notifications/read-all', [NotificationController::class, 'markAllRead'])
        ->middleware('throttle:write')->name('api.notifications.read-all');
    // After read-all, or the literal segment is captured as an id.
    Route::post('notifications/{id}/read', [NotificationController::class, 'markRead'])
        ->middleware('throttle:write')->name('api.notifications.read');

    // Push registration. Not itself a notification channel — it records where
    // to send, so Phase 5 has somewhere to deliver to.
    Route::get('devices', [DeviceController::class, 'index'])->name('api.devices.index');
    Route::post('devices', [DeviceController::class, 'register'])
        ->middleware('throttle:write')->name('api.devices.register');
    Route::delete('devices', [DeviceController::class, 'unregister'])
        ->middleware('throttle:write')->name('api.devices.unregister');

    // Attendance. The punch is throttled on top of the service's own cooldown:
    // the cooldown stops a double tap, the limiter stops a loop.
    Route::post('attendance/check', [AttendanceController::class, 'check'])
        ->middleware('throttle:punch')
        ->name('api.attendance.check');
    // The same punch made by scanning the office screen (A4.21). On the punch
    // limiter with the rest: it writes an attendance row.
    Route::post('attendance/qr', [AttendanceController::class, 'qr'])
        ->middleware('throttle:punch')
        ->name('api.attendance.qr');
    // Breaks share the punch limiter rather than the write one: they write an
    // attendance row like a punch does, and a loop on this endpoint costs the
    // same as a loop on that one.
    Route::post('attendance/break', [AttendanceController::class, 'break'])
        ->middleware('throttle:punch')
        ->name('api.attendance.break');
    // Delivering punches made with no signal (B2.4). A batch, and on the punch
    // limiter: it writes attendance rows, and 50 of them in one call is still
    // one call — the ceiling is on how often a handset may try, not how much
    // it carries.
    Route::post('attendance/sync', [AttendanceController::class, 'sync'])
        ->middleware('throttle:punch')
        ->name('api.attendance.sync');
    Route::get('attendance/today', [AttendanceController::class, 'today'])->name('api.attendance.today');
    Route::get('attendance/history', [AttendanceController::class, 'history'])->name('api.attendance.history');

    // Regularisation (A4.13) — raising only. Deciding one voids a punch and
    // writes a replacement, which is manage-attendance and stays on the web.
    // A manager has no step in this chain: leave is manager-then-HR, a
    // correction is HR's alone.
    Route::get('attendance/regularisations', [RegularisationController::class, 'index'])
        ->name('api.regularisations.index');
    Route::post('attendance/regularisations', [RegularisationController::class, 'store'])
        ->middleware('throttle:write')->name('api.regularisations.store');
    Route::post('attendance/regularisations/{regularisation}/cancel', [RegularisationController::class, 'cancel'])
        ->middleware('throttle:write')->name('api.regularisations.cancel');

    // Leave — the employee's own.
    Route::get('leave/balances', [LeaveController::class, 'balances'])->middleware('module:leave')->name('api.leave.balances');
    Route::get('leave/requests', [LeaveController::class, 'index'])->middleware('module:leave')->name('api.leave.index');
    Route::post('leave/requests', [LeaveController::class, 'store'])
        ->middleware('throttle:write')->middleware('module:leave')->name('api.leave.store');
    Route::get('leave/requests/{leaveRequest}', [LeaveController::class, 'show'])->middleware('module:leave')->name('api.leave.show');
    // The supporting file (B4.1). Reachable by the person who attached it and
    // by their line manager — the controller checks which, because the route
    // takes a bound model and route-model binding is the leak.
    Route::get('leave/requests/{leaveRequest}/attachment', [LeaveController::class, 'attachment'])
        ->middleware('module:leave')->name('api.leave.attachment');
    Route::post('leave/requests/{leaveRequest}/cancel', [LeaveController::class, 'cancel'])
        ->middleware('throttle:write')->middleware('module:leave')->name('api.leave.cancel');

    // The line-manager inbox. Permission-gated *and* scoped to the manager's own
    // reports in the controller — the permission alone reaches nobody else.
    Route::middleware('permission:approve-leave')->group(function () {
        Route::get('leave/approvals', [LeaveApprovalController::class, 'index'])->name('api.leave.approvals');
        Route::post('leave/approvals/{leaveRequest}/approve', [LeaveApprovalController::class, 'approve'])
            ->middleware('throttle:write')->name('api.leave.approve');
        Route::post('leave/approvals/{leaveRequest}/reject', [LeaveApprovalController::class, 'reject'])
            ->middleware('throttle:write')->name('api.leave.reject');

        // Who on my team is in today. Same gate as the inbox — a manager is
        // someone who approves for a team, and this answers for that same team.
        Route::get('team/attendance', [TeamController::class, 'attendance'])
            ->name('api.team.attendance');

        // The team's published roster (B7.3). Same gate and same team as the
        // line above; published only, so a manager never sees a draft their
        // staff cannot.
        Route::get('team/roster', [TeamController::class, 'roster'])
            ->name('api.team.roster');

        // Who on my team is off, and when (B4.6) — the month grid the web
        // dashboard has had since A6.7. Same gate and same team again: a
        // manager already reads each of these in the approval inbox above, so
        // this arranges what they can see by day rather than widening it.
        Route::get('team/leave-calendar', [TeamController::class, 'leaveCalendar'])
            ->name('api.team.leave-calendar');
    });

    // The employee's own documents (B3.7). No employee id in either route —
    // the vault is HR's, and the only thing the app can reach is the caller's
    // own shelf of it.
    Route::get('documents', [DocumentController::class, 'index'])->name('api.documents.index');
    Route::get('documents/{document}', [DocumentController::class, 'download'])
        ->name('api.documents.download');

    // Who else works here (B3.8). The only endpoint that answers about other
    // people, so it carries the least: no PII beyond a job title, and contact
    // details only where the company has switched them on.
    Route::get('directory', [DirectoryController::class, 'index'])->name('api.directory.index');

    // ---- HR on the phone (client requirement, 2026-09-22) ----
    //
    // A second decision surface, not a second copy of the manager's. The inbox
    // above is the *manager* step, scoped to one manager's reports, and its
    // approve button only passes a request up. This is where the days are
    // committed, so the gates are the ones the web uses on the register:
    // `manage-leave` to look, and `approve-leave` as well to decide. A line
    // manager holds the second and not the first, which is what keeps them
    // out of here without a new rule being invented.
    Route::prefix('hr')->middleware('permission:manage-leave')->group(function () {
        Route::get('leave/approvals', [HrLeaveController::class, 'index'])
            ->name('api.hr.leave.approvals');
        Route::get('leave/decided', [HrLeaveController::class, 'decided'])
            ->name('api.hr.leave.decided');
        Route::get('leave/{leaveRequest}/attachment', [HrLeaveController::class, 'attachment'])
            ->name('api.hr.leave.attachment');

        Route::middleware('permission:approve-leave')->group(function () {
            Route::post('leave/{leaveRequest}/approve', [HrLeaveController::class, 'approve'])
                ->middleware('throttle:write')->name('api.hr.leave.approve');
            Route::post('leave/{leaveRequest}/reject', [HrLeaveController::class, 'reject'])
                ->middleware('throttle:write')->name('api.hr.leave.reject');
        });
    });

    // The employee register (client requirement, 2026-09-22). `manage-employees`
    // is the same gate the web puts on the employee screens, and the same one a
    // manager deliberately does not hold — a supervisor needs to know who is on
    // shift, not somebody's national id. Read-only: onboarding stays at a desk.
    Route::prefix('hr')->middleware('permission:manage-employees')->group(function () {
        Route::get('employees', [HrEmployeeController::class, 'index'])
            ->name('api.hr.employees.index');
        Route::get('employees/{employee}', [HrEmployeeController::class, 'show'])
            ->name('api.hr.employees.show');
        Route::get('employees/{employee}/leave', [HrEmployeeController::class, 'leave'])
            ->name('api.hr.employees.leave');
        Route::get('employees/{employee}/attendance', [HrEmployeeController::class, 'attendance'])
            ->name('api.hr.employees.attendance');
    });

    Route::get('schedule', [ScheduleController::class, 'index'])->name('api.schedule');

    Route::get('profile', [ProfileController::class, 'show'])->name('api.profile.show');
    Route::put('profile', [ProfileController::class, 'update'])
        ->middleware('throttle:write')->name('api.profile.update');
    // The employee record rather than the account (B3.2): where they live and
    // who to call. A separate route because it is a separate table, and an
    // account with no employee row has nothing here to write.
    Route::put('profile/details', [ProfileController::class, 'updateDetails'])
        ->middleware('throttle:write')->name('api.profile.details');
    Route::put('profile/password', [ProfileController::class, 'updatePassword'])
        ->middleware('throttle:write')->name('api.profile.password');
});
