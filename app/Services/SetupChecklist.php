<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The first steps after a new company pays (SaaS onboarding).
 *
 * Worked out from what the company has actually done, not ticked by hand, so
 * it cannot say "done" about something that is not. Shown on the dashboard
 * and the Billing page on the web, and sent to the app with the billing
 * summary, until every step is done.
 */
class SetupChecklist
{
    /** @return array<int, array{key: string, label: string, done: bool, url: ?string}> */
    public function for(Company $company): array
    {
        $id = $company->id;
        $userIds = User::where('company_id', $id)->pluck('id');

        // The starter "Main office" with nothing filled in does not count as
        // having set up a branch.
        $branches = Office::where('company_id', $id)
            ->where(fn ($q) => $q->whereNotNull('address')->orWhereNotNull('latitude')->orWhere('name', '!=', 'Main office'))
            ->exists();

        $staff = User::where('company_id', $id)
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['hr', 'manager'])->orWhereNotNull('company_id'))
            ->exists();

        // Somebody other than the owner signed in from the app.
        $onApp = DB::table('personal_access_tokens')
            ->where('tokenable_type', (new User)->getMorphClass())
            ->whereIn('tokenable_id', $userIds->reject(fn ($u) => $u === $company->owner_user_id))
            ->exists();

        return [
            ['key' => 'branch',    'label' => 'Set up your branches',             'done' => $branches, 'url' => route('offices.index')],
            ['key' => 'employees', 'label' => 'Add your employees',               'done' => Employee::where('company_id', $id)->exists(), 'url' => route('employees.index')],
            ['key' => 'staff',     'label' => 'Invite HR users or managers',      'done' => $staff, 'url' => route('employees.index')],
            ['key' => 'app',       'label' => 'Get your team on the KEMP app',    'done' => $onApp, 'url' => null],
            ['key' => 'logo',      'label' => 'Add your company logo',            'done' => (bool) $company->logo, 'url' => route('company.index')],
        ];
    }

    public function complete(Company $company): bool
    {
        return collect($this->for($company))->every(fn ($step) => $step['done']);
    }
}
