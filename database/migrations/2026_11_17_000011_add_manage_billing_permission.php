<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Grant `manage-billing` to admin (SaaS phase 3): who sees the Billing page,
 * the pay screen in the app, and is redirected there while the company is
 * held. A migration and not only the seeder — see trap 26 and
 * 2026_09_11_000002_add_manage_announcements_permission.php.
 */
return new class extends Migration
{
    public const PERMISSION = 'manage-billing';

    public function up(): void
    {
        if (! Role::query()->exists()) {
            return;
        }

        $permission = Permission::firstOrCreate(['name' => self::PERMISSION, 'guard_name' => 'web']);

        Role::where('name', 'admin')->where('guard_name', 'web')->first()?->givePermissionTo($permission);

        app()['cache']->forget('spatie.permission.cache');
    }

    public function down(): void
    {
        Permission::where('name', self::PERMISSION)->where('guard_name', 'web')->delete();

        app()['cache']->forget('spatie.permission.cache');
    }
};
