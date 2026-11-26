<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\EmployeeDocument;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Remove a company and everything it owns, for good (SaaS).
 *
 * Only ever reached from `emp:billing-sweep`, for a company whose
 * subscription ended at least `billing.purge_after_days` ago, after the owner
 * and admins were warned twice and offered a data export.
 *
 * **Query builder, not models, on purpose.** Attendance, the activity log and
 * the audit trail refuse deletes at the model (`static::deleting` throws) —
 * which is right for a living company, where a deleted punch is a hole in a
 * payroll record. A purge is the one case where everything goes, so it works
 * below those guards, table by table, inside one transaction: either the whole
 * company is gone or none of it is.
 *
 * Which tables: every table with a `company_id` column, found at run time so a
 * table added next year is not silently left behind; plus the rows that hang
 * off a *user* (tokens, notifications, role links, sessions) and the files on
 * disk (avatars, documents, leave attachments, the logo), which are removed
 * only after the database transaction has committed.
 */
class CompanyPurger
{
    /** Deleted last, because other company tables point at them. */
    private const PARENTS = [
        'shift_assignments', 'shift_swap_requests', 'leave_requests', 'leave_balances',
        'employees', 'offices', 'departments', 'designations', 'shifts', 'leave_types',
    ];

    /** Handled by hand, before the generic pass. */
    private const SPECIAL = ['companies', 'users', 'roles', 'subscriptions'];

    /** @return array<string, int>  rows removed per table */
    public function purge(Company $company): array
    {
        $id = $company->id;
        $name = $company->name;
        $files = $this->files($company);
        $counts = [];

        DB::transaction(function () use ($id, &$counts) {
            $userIds = DB::table('users')->where('company_id', $id)->pluck('id')->all();
            $emails = DB::table('users')->where('company_id', $id)->pluck('email')->all();
            $userType = (new User)->getMorphClass();

            // What hangs off the company's users rather than the company.
            $counts['personal_access_tokens'] = DB::table('personal_access_tokens')
                ->where('tokenable_type', $userType)->whereIn('tokenable_id', $userIds)->delete();
            $counts['notifications'] = DB::table('notifications')
                ->where('notifiable_type', $userType)->whereIn('notifiable_id', $userIds)->delete();
            $counts['model_has_roles'] = DB::table('model_has_roles')
                ->where('model_type', $userType)->whereIn('model_id', $userIds)->delete();
            $counts['model_has_permissions'] = DB::table('model_has_permissions')
                ->where('model_type', $userType)->whereIn('model_id', $userIds)->delete();
            if (Schema::hasTable('sessions')) {
                $counts['sessions'] = DB::table('sessions')->whereIn('user_id', $userIds)->delete();
            }
            $counts['password_reset_tokens'] = DB::table('password_reset_tokens')->whereIn('email', $emails)->delete();
            foreach (['push_devices', 'user_offices'] as $table) {
                if (Schema::hasTable($table)) {
                    $counts[$table] = DB::table($table)->whereIn('user_id', $userIds)->delete();
                }
            }
            // Sign-ins recorded against these people before they had a company row.
            $counts['activity_logs (by user)'] = DB::table('activity_logs')->whereIn('user_id', $userIds)->delete();

            // The company's own roles, and their grants.
            $roleIds = DB::table('roles')->where('company_id', $id)->pluck('id')->all();
            DB::table('role_has_permissions')->whereIn('role_id', $roleIds)->delete();
            DB::table('model_has_roles')->whereIn('role_id', $roleIds)->delete();
            $counts['roles'] = DB::table('roles')->whereIn('id', $roleIds)->delete();

            // Stripe's mirror rows (the Stripe customer itself stays in Stripe:
            // invoices are the platform owner's accounting record).
            $subscriptionIds = DB::table('subscriptions')->where('company_id', $id)->pluck('id')->all();
            DB::table('subscription_items')->whereIn('subscription_id', $subscriptionIds)->delete();
            $counts['subscriptions'] = DB::table('subscriptions')->whereIn('id', $subscriptionIds)->delete();

            // Every other table with a company_id: children first, parents last.
            $tables = collect(Schema::getTables())->pluck('name')
                ->reject(fn ($t) => in_array($t, self::SPECIAL, true))
                ->filter(fn ($t) => Schema::hasColumn($t, 'company_id'))
                ->sortBy(fn ($t) => (int) array_search($t, self::PARENTS, true) + (in_array($t, self::PARENTS, true) ? 1000 : 0))
                ->values();

            foreach ($tables as $table) {
                $counts[$table] = DB::table($table)->where('company_id', $id)->delete();
            }

            $counts['users'] = DB::table('users')->where('company_id', $id)->delete();
            $counts['companies'] = DB::table('companies')->where('id', $id)->delete();
        });

        // After the commit: a rolled-back purge must not have taken the files.
        foreach ($files as [$disk, $path]) {
            Storage::disk($disk)->delete($path);
        }

        // A tombstone on the platform's own trail (no company, no user): that
        // the company existed and was removed, and when. Nothing else remains.
        ActivityLog::record(
            event: ActivityLog::COMPANY_STATUS_CHANGED,
            description: "Company #{$id} \"{$name}\" and all its data permanently deleted, "
                . config('billing.purge_after_days') . ' days after its subscription ended',
            actorLabel: 'billing sweep',
        );

        return array_filter($counts);
    }

    /** @return array<int, array{0: string, 1: string}>  [disk, path] */
    private function files(Company $company): array
    {
        $files = [];

        if ($company->logo) {
            $files[] = ['public', $company->logo];
        }

        foreach (DB::table('employees')->where('company_id', $company->id)->whereNotNull('avatar')->pluck('avatar') as $path) {
            $files[] = ['public', $path];
        }

        foreach (DB::table('employee_documents')->where('company_id', $company->id)->pluck('path') as $path) {
            $files[] = [EmployeeDocument::DISK, $path];
        }

        foreach (DB::table('leave_requests')->where('company_id', $company->id)->whereNotNull('attachment')->pluck('attachment') as $path) {
            $files[] = [LeaveRequest::ATTACHMENT_DISK, $path];
        }

        return $files;
    }
}
