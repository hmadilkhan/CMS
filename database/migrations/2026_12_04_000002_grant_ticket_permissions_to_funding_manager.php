<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lets the Funding Manager work service tickets from a project page:
 *
 *  - View Tickets    the Tickets tab and its ticket details (already granted
 *                    by 2026_08_28_000006; repeated here, it is skipped).
 *  - Create Tickets  the Create Ticket form on the Tickets tab.
 *  - Edit Tickets    NEW permission: change a ticket's status / notes. Until
 *                    now only the Service Manager it is assigned to could.
 *
 * Done with permissions rather than the Service Manager role, which would also
 * put Funding Managers in every ticket's "Assigned Person" list, replace their
 * dashboard and narrow their project lists. Other roles can be given these from
 * User Management → Roles Permissions.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['View Tickets', 'Create Tickets', 'Edit Tickets'];

    public function up(): void
    {
        $now = now();

        foreach (self::PERMISSIONS as $name) {
            $exists = DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->exists();

            if (! $exists) {
                DB::table('permissions')->insert([
                    'name' => $name,
                    'guard_name' => 'web',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        $roleId = DB::table('roles')->where('name', 'Funding Manager')->where('guard_name', 'web')->value('id');

        if ($roleId) {
            $permissionIds = DB::table('permissions')
                ->whereIn('name', self::PERMISSIONS)
                ->where('guard_name', 'web')
                ->pluck('id');

            foreach ($permissionIds as $permissionId) {
                $granted = DB::table('role_has_permissions')
                    ->where('role_id', $roleId)
                    ->where('permission_id', $permissionId)
                    ->exists();

                if (! $granted) {
                    DB::table('role_has_permissions')->insert([
                        'role_id' => $roleId,
                        'permission_id' => $permissionId,
                    ]);
                }
            }
        }

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Takes back what this migration added: the Edit Tickets permission
     * (from every role and user) and Create Tickets from the Funding Manager.
     * View Tickets belongs to the zones migration and is left alone.
     */
    public function down(): void
    {
        $editId = DB::table('permissions')->where('name', 'Edit Tickets')->where('guard_name', 'web')->value('id');

        if ($editId) {
            DB::table('role_has_permissions')->where('permission_id', $editId)->delete();
            DB::table('model_has_permissions')->where('permission_id', $editId)->delete();
            DB::table('permissions')->where('id', $editId)->delete();
        }

        $roleId = DB::table('roles')->where('name', 'Funding Manager')->where('guard_name', 'web')->value('id');
        $createId = DB::table('permissions')->where('name', 'Create Tickets')->where('guard_name', 'web')->value('id');

        if ($roleId && $createId) {
            DB::table('role_has_permissions')
                ->where('role_id', $roleId)
                ->where('permission_id', $createId)
                ->delete();
        }

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
