<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        $tables = config('permission.table_names');
        $permissionsTable = $tables['permissions'] ?? null;
        $rolesTable = $tables['roles'] ?? null;
        $rolePermissionsTable = $tables['role_has_permissions'] ?? null;

        foreach ([$permissionsTable, $rolesTable, $rolePermissionsTable] as $table) {
            if (! is_string($table) || $table === '' || ! Schema::hasTable($table)) {
                throw new RuntimeException('Essential permission tables are unavailable.');
            }
        }

        DB::transaction(function () use ($permissionsTable, $rolesTable, $rolePermissionsTable): void {
            $permissionId = DB::table($permissionsTable)
                ->where('name', 'statistics.view')
                ->where('guard_name', 'web')
                ->value('id');

            if (! $permissionId) {
                $permissionId = DB::table($permissionsTable)->insertGetId([
                    'name' => 'statistics.view',
                    'guard_name' => 'web',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $roleIds = DB::table($rolesTable)
                ->where('guard_name', 'web')
                ->whereIn('name', ['administrador', 'caja_finanzas'])
                ->pluck('id');

            foreach ($roleIds as $roleId) {
                DB::table($rolePermissionsTable)->insertOrIgnore([
                    'permission_id' => $permissionId,
                    'role_id' => $roleId,
                ]);
            }
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $tables = config('permission.table_names');
        $permissionsTable = $tables['permissions'] ?? null;
        $rolePermissionsTable = $tables['role_has_permissions'] ?? null;

        if (! is_string($permissionsTable)
            || ! is_string($rolePermissionsTable)
            || ! Schema::hasTable($permissionsTable)
            || ! Schema::hasTable($rolePermissionsTable)) {
            return;
        }

        DB::transaction(function () use ($permissionsTable, $rolePermissionsTable): void {
            $permissionId = DB::table($permissionsTable)
                ->where('name', 'statistics.view')
                ->where('guard_name', 'web')
                ->value('id');

            if (! $permissionId) {
                return;
            }

            DB::table($rolePermissionsTable)
                ->where('permission_id', $permissionId)
                ->delete();

            DB::table($permissionsTable)
                ->where('id', $permissionId)
                ->delete();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
