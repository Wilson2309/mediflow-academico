<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tables = config('permission.table_names');
        $rolesTable = $tables['roles'] ?? null;
        $modelHasRolesTable = $tables['model_has_roles'] ?? null;

        $this->ensureRequiredStructure($rolesTable, $modelHasRolesTable);

        $rolePivotKey = config('permission.column_names.role_pivot_key') ?: 'role_id';
        $modelMorphKey = config('permission.column_names.model_morph_key') ?: 'model_id';

        DB::transaction(function () use ($rolesTable, $modelHasRolesTable, $rolePivotKey, $modelMorphKey): void {
            DB::table('clinics')
                ->orderBy('id')
                ->lockForUpdate()
                ->chunkById(100, function ($clinics) use ($rolesTable, $modelHasRolesTable, $rolePivotKey, $modelMorphKey): void {
                    foreach ($clinics as $clinic) {
                        $branchId = $this->ensurePrimaryBranch($clinic);

                        $memberships = DB::table('clinic_user')
                            ->join($rolesTable.' as membership_roles', 'membership_roles.id', '=', 'clinic_user.role_id')
                            ->where('clinic_user.clinic_id', $clinic->id)
                            ->where('clinic_user.membership_status', 'active')
                            ->where('membership_roles.guard_name', 'web')
                            ->where('membership_roles.name', '!=', 'super_admin')
                            ->whereNotExists(function ($query) use ($rolesTable, $modelHasRolesTable, $rolePivotKey, $modelMorphKey): void {
                                $query->selectRaw('1')
                                    ->from($modelHasRolesTable.' as platform_assignments')
                                    ->join($rolesTable.' as platform_roles', 'platform_roles.id', '=', 'platform_assignments.'.$rolePivotKey)
                                    ->whereColumn('platform_assignments.'.$modelMorphKey, 'clinic_user.user_id')
                                    ->where('platform_assignments.model_type', User::class)
                                    ->where('platform_roles.name', 'super_admin')
                                    ->where('platform_roles.guard_name', 'web');
                            })
                            ->orderBy('clinic_user.user_id')
                            ->lockForUpdate()
                            ->get(['clinic_user.user_id']);

                        foreach ($memberships as $membership) {
                            $this->ensureBranchAccess($branchId, (int) $clinic->id, (int) $membership->user_id);
                        }
                    }
                }, 'id');
        });
    }

    public function down(): void
    {
        // The following rollback migrations drop branch_user and branches.
        // Removing rows here would make a partial rollback unnecessarily destructive.
    }

    private function ensurePrimaryBranch(object $clinic): int
    {
        $existingId = DB::table('branches')
            ->where('clinic_id', $clinic->id)
            ->where('is_primary', true)
            ->value('id');

        if ($existingId !== null) {
            return (int) $existingId;
        }

        $attributes = [
            'clinic_id' => (int) $clinic->id,
            'name' => (string) $clinic->name,
            'status' => 'active',
            'is_primary' => true,
            'address' => $clinic->address,
            'country' => $clinic->country,
            'state' => $clinic->state,
            'city' => $clinic->city,
            'phone' => $clinic->phone,
            // Clinic email is organizational/ambiguous and is not copied.
            'email' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        try {
            return (int) DB::table('branches')->insertGetId($attributes);
        } catch (QueryException $exception) {
            $existingId = DB::table('branches')
                ->where('clinic_id', $clinic->id)
                ->where('is_primary', true)
                ->value('id');

            if ($existingId === null) {
                throw $exception;
            }

            return (int) $existingId;
        }
    }

    private function ensureBranchAccess(int $branchId, int $clinicId, int $userId): void
    {
        $query = DB::table('branch_user')
            ->where('branch_id', $branchId)
            ->where('user_id', $userId);

        if ($query->exists()) {
            return;
        }

        try {
            DB::table('branch_user')->insert([
                'branch_id' => $branchId,
                'clinic_id' => $clinicId,
                'user_id' => $userId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (QueryException $exception) {
            if (! $query->exists()) {
                throw $exception;
            }
        }
    }

    private function ensureRequiredStructure(mixed $rolesTable, mixed $modelHasRolesTable): void
    {
        if (! Schema::hasTable('clinics')
            || ! Schema::hasTable('branches')
            || ! Schema::hasTable('branch_user')
            || ! Schema::hasTable('clinic_user')
            || ! is_string($rolesTable)
            || $rolesTable === ''
            || ! is_string($modelHasRolesTable)
            || $modelHasRolesTable === ''
            || ! Schema::hasTable($rolesTable)
            || ! Schema::hasTable($modelHasRolesTable)) {
            throw new RuntimeException('Primary branch backfill could not be completed.');
        }
    }
};
