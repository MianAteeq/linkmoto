<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use App\Models\Admin;

/**
 * Seeds the admin-guard permissions that gate the admin sidebar
 * (Modules/Admin/Resources/views/admin/layout/sidebar.blade.php) and the
 * user-group editor (Permission::where('group_type','ADMIN')->groupBy('type')).
 *
 * The original rows lived only in the database; the names and groupings come
 * from the can() gates in the sidebar plus the commented originals in
 * RoleSeeder. Runs after PermissionSeeder in DatabaseSeeder. Idempotent:
 * updateOrCreate + syncPermissions are safe to re-run.
 */
class AdminPermissionsSeeder extends Seeder
{
    public function run()
    {
        $groups = [
            'Directory' => ['Admin User', 'Admin User Group'],
            'Business Registrations Permissions' => ['Prospects', 'Interests', 'Applications', 'Registered'],
            'Business Billing Permissions' => ['Subscriptions', 'Invoices', 'Payments'],
            // Phase 7 Finance. Requesting an adjustment and approving one are separate permissions on purpose, and
            // only the Administrator role gets both. 'Payments' is reused from the billing group above instead of
            // being relisted here: moving an existing permission between groups would silently reorganise the
            // user-group editor on deployments that already assigned it.
            'Business Finance Permissions' => [
                'Finance Overview', 'Commercial Invoices', 'Statements', 'Credit Notes', 'Debit Notes', 'Refunds',
                'Adjustment Request', 'Adjustment Approve', 'VAT Configuration', 'Reconciliation', 'Financial Reports',
            ],
            'Hub Users Permissions' => ['Hub User', 'Subscriptions User', 'Invoice User', 'Payments User'],
            'Product settings' => ['Plans', 'Products', 'Reference Data'],
        ];

        $permissions = [];
        foreach ($groups as $type => $names) {
            foreach ($names as $name) {
                $permissions[] = Permission::updateOrCreate(
                    ['name' => $name, 'guard_name' => 'admin'],
                    ['type' => $type, 'group_type' => 'ADMIN']
                );
            }
        }

        $role = Role::updateOrCreate(
            ['name' => 'Administrator', 'guard_name' => 'admin'],
            ['type' => 'ADMIN', 'group_type' => 'System Default', 'vender_id' => 0]
        );
        $role->syncPermissions($permissions);

        $admin = Admin::find(1);
        if ($admin) {
            $admin->assignRole($role);
        }
    }
}
