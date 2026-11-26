<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Employee codes and emails are unique per company, not per platform.
 *
 * Both were globally unique from the first migration, which was right while
 * the install served one company. With a second customer on the same
 * database, that customer's first employee is EMP-0001 too — and the insert
 * died on the constraint with a 500, because the per-company numbering in
 * EmployeeController::nextCode() had no way to see the other company's row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropUnique('employees_employee_code_unique');
            $table->dropUnique('employees_email_unique');

            $table->unique(['company_id', 'employee_code'], 'employees_company_code_unique');
            $table->unique(['company_id', 'email'], 'employees_company_email_unique');
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropUnique('employees_company_code_unique');
            $table->dropUnique('employees_company_email_unique');

            $table->unique('employee_code');
            $table->unique('email');
        });
    }
};
