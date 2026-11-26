<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Company;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Roles & Permissions, as a company admin sees it.
 *
 * Two kinds of role on one screen:
 *
 *  - The four **built-in** roles (admin, hr, manager, employee). Single rows
 *    shared by every company, so editing one here would rewrite every other
 *    customer's staff. Editable only while the install has one company;
 *    after that the platform owner edits them from /platform/roles.
 *  - The company's **own** roles (`roles.company_id` = this company). Created,
 *    edited and deleted here, listed and assignable only inside this company,
 *    and limited to the permissions the platform owner left switched on for it.
 */
class RoleController extends Controller
{
    /**
     * Descending scope, not creation order. Anything this list does not name
     * sorts after them alphabetically rather than vanishing.
     */
    private const ORDER = ['admin', 'hr', 'manager', 'employee'];

    public function index()
    {
        $companyId = $this->companyId();
        $company = Company::findOrFail($companyId);

        // Counted inside this company. The built-in roles are shared rows, so
        // a bare withCount('users') counted every customer's staff.
        $count = ['users' => fn ($q) => $q->where('company_id', $companyId)];

        $roles = Role::whereNull('company_id')
            ->withCount($count)
            ->with('permissions')
            ->get()
            ->sortBy(fn (Role $role) => [
                array_search($role->name, self::ORDER, true) === false
                    ? count(self::ORDER)
                    : array_search($role->name, self::ORDER, true),
                $role->name,
            ])
            ->values();

        $customRoles = Role::where('company_id', $companyId)
            ->withCount($count)
            ->with('permissions')
            ->orderBy('label')
            ->get();

        return view('roles.index', [
            'roles'       => $roles,
            'customRoles' => $customRoles,
            // Only what the platform owner left on for this company can be granted.
            'permissions' => Permission::orderBy('id')->get()
                ->filter(fn (Permission $p) => $company->allowsPermission($p->name))
                ->values(),
            'editable'    => self::editable(),
        ]);
    }

    /** Create one of this company's own roles. */
    public function store(Request $request)
    {
        $companyId = $this->companyId();

        $data = $request->validate([
            'label'         => ['required', 'string', 'max:60',
                Rule::unique('roles', 'label')->where('company_id', $companyId),
                Rule::notIn(['Admin', 'HR', 'Manager', 'Employee', 'admin', 'hr', 'manager', 'employee'])],
            'permissions'   => 'array',
            'permissions.*' => 'string|exists:permissions,name',
        ]);

        $role = Role::create([
            // Unique per guard in Spatie; two companies may both want "Supervisor".
            'name'       => 'c' . $companyId . '-' . Str::slug($data['label']) . '-' . Str::lower(Str::random(5)),
            'guard_name' => 'web',
        ]);
        $role->forceFill(['company_id' => $companyId, 'label' => $data['label']])->save();

        $role->syncPermissions($this->allowed($data['permissions'] ?? []));

        ActivityLog::record(
            event: ActivityLog::PERMISSION_CHANGED,
            description: "Created the role '{$data['label']}'",
            subject: $role,
        );

        return back()->with('success', "Role '{$data['label']}' created. Give it to people from their employee record.");
    }

    public function update(Request $request, Role $role)
    {
        $custom = $this->ownCustomRole($role);

        abort_if(! $custom && ! self::editable(), 403,
            'Built-in roles are shared by every company on this platform and can only be changed by the platform owner.');

        $data = $request->validate([
            'permissions' => 'array',
            'permissions.*' => 'string|exists:permissions,name',
        ]);

        // The form only lists permissions inside the company's ceiling, so
        // anything outside it that the role already holds was never on screen
        // and must survive the save — it comes back when the module does.
        $company = Company::findOrFail($this->companyId());
        $hidden = $role->permissions->pluck('name')
            ->reject(fn (string $p) => $company->allowsPermission($p))
            ->all();

        $role->syncPermissions(array_merge($this->allowed($data['permissions'] ?? []), $hidden));

        $name = $role->label ?? $role->name;

        ActivityLog::record(
            event: ActivityLog::PERMISSION_CHANGED,
            description: "Changed the permissions of the '{$name}' role",
            subject: $role,
        );

        return back()->with('success', "Permissions updated for the '{$name}' role.");
    }

    public function destroy(Role $role)
    {
        abort_unless($this->ownCustomRole($role), 404);

        if ($role->users()->exists()) {
            return back()->with('error', "'{$role->label}' is still held by somebody. Give them another role first.");
        }

        $label = $role->label;
        $role->delete();

        ActivityLog::record(
            event: ActivityLog::PERMISSION_CHANGED,
            description: "Deleted the role '{$label}'",
        );

        return back()->with('success', "Role '{$label}' deleted.");
    }

    /**
     * Can a company admin edit the *built-in* roles?
     *
     * Only while the install has a single company. As soon as a second one
     * exists the four shared rows belong to the platform owner.
     */
    public static function editable(): bool
    {
        return Company::count() <= 1;
    }

    /** True for this company's own role; 404 for another company's. */
    private function ownCustomRole(Role $role): bool
    {
        if ($role->company_id === null) {
            return false;
        }

        abort_unless((int) $role->company_id === $this->companyId(), 404);

        return true;
    }

    /**
     * Drop anything outside the company's ceiling — a crafted form cannot
     * grant a permission the platform owner switched off.
     *
     * @param  array<int, string>  $permissions
     * @return array<int, string>
     */
    private function allowed(array $permissions): array
    {
        $company = Company::findOrFail($this->companyId());

        return array_values(array_filter($permissions, fn (string $p) => $company->allowsPermission($p)));
    }
}
