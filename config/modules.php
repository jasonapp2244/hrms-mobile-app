<?php

/*
|--------------------------------------------------------------------------
| Modules the platform owner can switch on or off per company
|--------------------------------------------------------------------------
|
| Each module names the permissions that belong to it. When a module is off
| for a company, nobody in that company holds those permissions — whatever
| their role says — so the menus, the routes behind `permission:` middleware,
| and the `can` block the app reads all close together. The module's own
| self-service routes (an employee asking for leave needs no permission) are
| closed by the `module:` route middleware as well.
|
| Switching a module off hides it; it never deletes the company's data.
|
| `core` permissions are not listed here and can never be switched off:
| without them a company cannot manage its own people or pay its bill.
|
*/

return [

    'modules' => [
        'leave' => [
            'label'       => 'Leave',
            'description' => 'Leave requests, approvals, balances and leave types.',
            'permissions' => ['manage-leave', 'approve-leave'],
        ],
        'shifts' => [
            'label'       => 'Shifts & roster',
            'description' => 'Shift patterns, the roster and shift swaps.',
            'permissions' => ['manage-shifts', 'approve-swaps'],
        ],
        'team' => [
            'label'       => 'Manager team area',
            'description' => 'Managers see and approve for their own direct reports.',
            'permissions' => ['view-team'],
        ],
        'reports' => [
            'label'       => 'Reports & exports',
            'description' => 'Attendance and leave reports, PDF and Excel exports.',
            'permissions' => ['view-reports', 'export-reports'],
        ],
        'announcements' => [
            'label'       => 'Announcements',
            'description' => 'Company-wide announcements with push notifications.',
            'permissions' => ['manage-announcements'],
        ],
        'import' => [
            'label'       => 'Bulk employee import',
            'description' => 'Uploading employees from a CSV file.',
            'permissions' => ['import-employees'],
        ],
    ],

];
