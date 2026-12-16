<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Gratuity permissions, granted to every role that already holds the
     * matching payroll-run permission (as was done for Loans & Advances).
     * Changing a percentage is tied to editing payroll runs; paying gratuity
     * out is tied to processing payroll.
     */
    private const MAP = [
        'manage-payroll-runs'     => ['manage-gratuity',     'Manage Gratuity',     'Can see gratuity balances and history'],
        'manage-any-payroll-runs' => ['manage-any-gratuity', 'Manage All Gratuity', 'Manage gratuity of all employees'],
        'manage-own-payroll-runs' => ['manage-own-gratuity', 'Manage Own Gratuity', 'Manage gratuity created by own'],
        'edit-payroll-runs'       => ['edit-gratuity',       'Edit Gratuity',       'Can switch gratuity on or off, change percentages and add opening balances'],
        'process-payroll-runs'    => ['pay-gratuity',        'Pay Gratuity',        'Can pay gratuity out and reverse payments'],
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::MAP as $sourceName => [$newName, $label, $description]) {
            $permId = DB::table('permissions')->where('name', $newName)->where('guard_name', 'web')->value('id');
            if (!$permId) {
                $permId = DB::table('permissions')->insertGetId([
                    'module'      => 'employee_gratuity',
                    'name'        => $newName,
                    'guard_name'  => 'web',
                    'label'       => $label,
                    'description' => $description,
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ]);
            }

            $sourceId = DB::table('permissions')->where('name', $sourceName)->where('guard_name', 'web')->value('id');
            if (!$sourceId) {
                continue;
            }

            $roleIds = DB::table('role_has_permissions')->where('permission_id', $sourceId)->pluck('role_id');
            foreach ($roleIds as $roleId) {
                $already = DB::table('role_has_permissions')
                    ->where('permission_id', $permId)
                    ->where('role_id', $roleId)
                    ->exists();
                if (!$already) {
                    DB::table('role_has_permissions')->insert([
                        'permission_id' => $permId,
                        'role_id'       => $roleId,
                    ]);
                }
            }
        }

        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        $names = array_column(array_values(self::MAP), 0);
        $ids = DB::table('permissions')->whereIn('name', $names)->pluck('id');
        if ($ids->isNotEmpty()) {
            DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
            DB::table('permissions')->whereIn('id', $ids)->delete();
        }

        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();
    }
};
