<?php

namespace Tests\Feature\Saas;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Shared fixture for the SaaS tests: a company with an admin, an HR user, and
 * an employee with a login, in a chosen subscription status.
 */
abstract class SaasTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    /** @return array{company: Company, office: Office, admin: User, hr: User, staff: User, employee: Employee} */
    protected function company(string $name = 'Sunrise', string $status = Company::STATUS_ACTIVE, string $mode = Company::BILLING_STRIPE): array
    {
        $company = Company::create(['name' => $name, 'timezone' => 'America/New_York', 'currency' => 'USD']);
        $company->forceFill(['status' => $status, 'billing_mode' => $mode])->save();

        $office = Office::create(['company_id' => $company->id, 'name' => "{$name} HQ"]);
        $slug = strtolower($name);

        $admin = $this->user("{$slug}.admin@example.com", $company, 'admin');
        $company->forceFill(['owner_user_id' => $admin->id])->save();
        $hr = $this->user("{$slug}.hr@example.com", $company, 'hr');
        $staff = $this->user("{$slug}.staff@example.com", $company, 'employee');

        $employee = Employee::create([
            'company_id' => $company->id, 'office_id' => $office->id, 'user_id' => $staff->id,
            'employee_code' => 'EMP-0001', 'first_name' => $name, 'last_name' => 'Staff', 'status' => 'active',
        ]);

        return array_merge(compact('office', 'admin', 'hr', 'staff', 'employee'), ['company' => $company->fresh()]);
    }

    protected function user(string $email, Company $company, string $role): User
    {
        $user = User::create([
            'name' => ucfirst(strtok($email, '@')), 'email' => $email,
            'password' => Hash::make('password-123'), 'company_id' => $company->id,
        ]);
        $user->assignRole($role);

        return $user;
    }
}
