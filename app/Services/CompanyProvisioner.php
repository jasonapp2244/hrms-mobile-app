<?php

namespace App\Services;

use App\Models\Company;
use App\Models\LeaveType;
use App\Models\Office;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

/**
 * Create a company and its owner, the one way it is done.
 *
 * Three doors lead here — `emp:install` on the command line, the self-service
 * sign-up in the app and on the web, and "Create company" in the platform
 * owner's panel — and each used to be a place a company could come out half
 * made: no roles seeded, an owner without the admin role, a company nobody can
 * sign in to. One transaction, one shape.
 *
 * The starter rows (a main office, two leave types) are what a new customer
 * needs before the first employee can clock in or ask for a day off. They are
 * ordinary rows the customer edits or deletes like any other.
 */
class CompanyProvisioner
{
    /**
     * @param  array{name: string, timezone: string, currency?: string, email?: string|null}  $company
     * @param  array{name: string, email: string, password: string}  $owner
     * @param  string  $status    Company::STATUS_* — a sign-up starts pending payment
     * @param  bool    $starterData  create the main office and default leave types
     */
    public function create(array $company, array $owner, string $status = Company::STATUS_ACTIVE, bool $starterData = true): User
    {
        $this->ensureRolesExist();

        return DB::transaction(function () use ($company, $owner, $status, $starterData) {
            $record = Company::create([
                'name'     => $company['name'],
                'timezone' => $company['timezone'],
                'currency' => $company['currency'] ?? 'USD',
                'email'    => $company['email'] ?? $owner['email'],
            ]);

            $record->forceFill([
                'status'       => $status,
                'billing_mode' => $status === Company::STATUS_PENDING
                    ? Company::BILLING_STRIPE
                    : Company::BILLING_COMPLIMENTARY,
            ])->save();

            $user = $this->addOwner($record, $owner);

            if ($starterData) {
                $this->starterData($record);
            }

            return $user;
        });
    }

    /** Attach an administrator to a company that already exists (emp:install --company-id). */
    public function addOwner(Company $company, array $owner): User
    {
        $this->ensureRolesExist();

        $user = User::create([
            'name'       => $owner['name'],
            'email'      => $owner['email'],
            // A sign-up arrives with the password already hashed (it waited
            // in signup_requests); everything else passes it in plain.
            'password'   => empty($owner['hashed']) ? Hash::make($owner['password']) : $owner['password'],
            'company_id' => $company->id,
            'is_active'  => true,
        ]);

        $user->assignRole('admin');

        if (! $company->owner_user_id) {
            $company->forceFill(['owner_user_id' => $user->id])->save();
        }

        return $user;
    }

    private function starterData(Company $company): void
    {
        Office::create([
            'company_id' => $company->id,
            'name'       => 'Main office',
            'is_active'  => true,
        ]);

        foreach ([
            ['name' => 'Annual Leave', 'code' => 'AL', 'days_per_year' => 10, 'is_paid' => true],
            ['name' => 'Sick Leave',   'code' => 'SL', 'days_per_year' => 5,  'is_paid' => true],
        ] as $type) {
            LeaveType::create($type + [
                'company_id'        => $company->id,
                'requires_approval' => true,
                'allow_half_day'    => true,
                'is_active'         => true,
            ]);
        }
    }

    /**
     * Roles are platform-wide rows. A database that has never been seeded has
     * none, and assignRole('admin') would throw — so seed them first. The
     * seeder is idempotent on a fresh database; on a live one the roles
     * already exist and it is never called (trap 26: it *replaces* grants).
     */
    private function ensureRolesExist(): void
    {
        if (! Role::where('name', 'admin')->exists()) {
            Artisan::call('db:seed', ['--class' => RolePermissionSeeder::class, '--force' => true]);
        }
    }
}
