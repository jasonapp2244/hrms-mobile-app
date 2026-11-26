<?php

namespace App\Services;

use App\Models\Company;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use ZipArchive;

/**
 * Everything a company would want to keep, as CSV files in one ZIP (SaaS).
 *
 * Offered on the Billing page and in the deletion warnings, so a company that
 * leaves can take its records with it before the purge. Plain CSV, one file
 * per subject, readable by any spreadsheet — a format nobody needs KEMP to open.
 */
class CompanyExport
{
    /** @return string  path to a temporary ZIP file; the caller deletes it */
    public function zip(Company $company): string
    {
        $path = tempnam(sys_get_temp_dir(), 'kemp-export-') . '.zip';
        $zip = new ZipArchive();

        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The export could not be created.');
        }

        $id = $company->id;

        $zip->addFromString('employees.csv', $this->csv(
            DB::table('employees')
                ->leftJoin('offices', 'offices.id', '=', 'employees.office_id')
                ->leftJoin('departments', 'departments.id', '=', 'employees.department_id')
                ->leftJoin('designations', 'designations.id', '=', 'employees.designation_id')
                ->where('employees.company_id', $id)
                ->orderBy('employees.employee_code')
                ->get([
                    'employees.employee_code', 'employees.first_name', 'employees.last_name', 'employees.email',
                    'employees.phone', 'offices.name as branch', 'departments.name as department',
                    'designations.name as designation', 'employees.status', 'employees.work_mode',
                    'employees.hire_date',
                ]),
        ));

        $zip->addFromString('attendance.csv', $this->csv(
            DB::table('attendance_logs')
                ->join('employees', 'employees.id', '=', 'attendance_logs.employee_id')
                ->leftJoin('offices', 'offices.id', '=', 'attendance_logs.office_id')
                ->where('employees.company_id', $id)
                ->orderBy('attendance_logs.scanned_at')
                ->get([
                    'employees.employee_code', 'attendance_logs.work_date', 'attendance_logs.scanned_at',
                    'attendance_logs.type', 'attendance_logs.status', 'attendance_logs.source',
                    'offices.name as branch', 'attendance_logs.voided_at',
                ]),
        ));

        $zip->addFromString('leave.csv', $this->csv(
            DB::table('leave_requests')
                ->join('employees', 'employees.id', '=', 'leave_requests.employee_id')
                ->leftJoin('leave_types', 'leave_types.id', '=', 'leave_requests.leave_type_id')
                ->where('leave_requests.company_id', $id)
                ->orderBy('leave_requests.start_date')
                ->get([
                    'employees.employee_code', 'leave_types.name as leave_type', 'leave_requests.start_date',
                    'leave_requests.end_date', 'leave_requests.days', 'leave_requests.status',
                    'leave_requests.reason', 'leave_requests.created_at',
                ]),
        ));

        $zip->addFromString('README.txt', "KEMP export for {$company->name}, made " . now()->toDateTimeString()
            . " UTC.\nTimes in attendance.csv are the company's local time ({$company->tz()}).\n");

        $zip->close();

        return $path;
    }

    /** @param  iterable<object>  $rows */
    private function csv(iterable $rows): string
    {
        $out = fopen('php://temp', 'r+');
        $header = false;

        foreach ($rows as $row) {
            $row = (array) $row;

            if (! $header) {
                fputcsv($out, array_keys($row));
                $header = true;
            }

            // Formula injection: a cell starting with = + - @ runs as a
            // formula when the file is opened in a spreadsheet.
            fputcsv($out, array_map(
                fn ($v) => is_string($v) && $v !== '' && str_contains('=+-@', $v[0]) ? "'" . $v : $v,
                $row,
            ));
        }

        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $csv === '' ? "no rows\n" : $csv;
    }
}
