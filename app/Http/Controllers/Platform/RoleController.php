<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * The four built-in roles (admin, hr, manager, employee), edited by the
 * platform owner. They are shared by every company — which is why a company
 * admin's own Roles screen shows them read-only and builds custom roles
 * instead (App\Http\Controllers\RoleController).
 */
class RoleController extends Controller
{
    public function index()
    {
        return view('platform.roles.index', [
            'roles'       => Role::whereNull('company_id')->with('permissions')->orderBy('id')->get(),
            'permissions' => Permission::orderBy('name')->get(),
        ]);
    }

    public function update(Request $request, Role $role)
    {
        abort_unless($role->company_id === null, 404);
        abort_if($role->name === 'admin', 403, 'The admin role always holds every permission.');

        $data = $request->validate([
            'permissions'   => 'array',
            'permissions.*' => 'string|exists:permissions,name',
        ]);

        $role->syncPermissions($data['permissions'] ?? []);

        ActivityLog::record(
            event: ActivityLog::PERMISSION_CHANGED,
            description: "Platform owner set the built-in '{$role->name}' role's permissions",
            subject: $role,
        );

        return back()->with('success', "Permissions updated for the built-in '{$role->name}' role, in every company.");
    }
}
