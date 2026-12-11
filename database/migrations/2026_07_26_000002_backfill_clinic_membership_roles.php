<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<int, string> */
    private const CLINICAL_ROLES = [
        'administrador',
        'recepcionista',
        'caja_finanzas',
        'medico',
    ];

    public function up(): void
    {
        $tables = config('permission.table_names');
        $rolesTable = $tables['roles'] ?? null;
        $modelHasRolesTable = $tables['model_has_roles'] ?? null;

        $this->ensureRequiredStructure($rolesTable, $modelHasRolesTable);

        $rolePivotKey = config('permission.column_names.role_pivot_key') ?: 'role_id';
        $modelMorphKey = config('permission.column_names.model_morph_key') ?: 'model_id';

        DB::transaction(function () use ($rolesTable, $modelHasRolesTable, $rolePivotKey, $modelMorphKey): void {
            $memberships = DB::table('clinic_user')
                ->select(['id', 'clinic_id', 'user_id', 'role_id'])
                ->lockForUpdate()
                ->get();

            if ($memberships->isEmpty()) {
                return;
            }

            $explicitRoleIds = $memberships
                ->pluck('role_id')
                ->filter(static fn ($roleId): bool => $roleId !== null)
                ->map(static fn ($roleId): int => (int) $roleId)
                ->unique()
                ->values();

            if ($explicitRoleIds->isNotEmpty()) {
                $explicitRoles = DB::table($rolesTable)
                    ->whereIn('id', $explicitRoleIds)
                    ->lockForUpdate()
                    ->get(['id', 'name', 'guard_name'])
                    ->keyBy('id');

                foreach ($explicitRoleIds as $roleId) {
                    $role = $explicitRoles->get($roleId);

                    if (! $role
                        || $role->guard_name !== 'web'
                        || ! in_array($role->name, self::CLINICAL_ROLES, true)) {
                        $this->failClosed();
                    }
                }
            }

            $membershipsWithoutRole = $memberships->filter(
                static fn (object $membership): bool => $membership->role_id === null,
            );

            if ($membershipsWithoutRole->isEmpty()) {
                return;
            }

            $userIds = $membershipsWithoutRole
                ->pluck('user_id')
                ->map(static fn ($userId): int => (int) $userId)
                ->unique()
                ->values();

            $globalClinicalRoles = DB::table($modelHasRolesTable.' as model_roles')
                ->join($rolesTable.' as roles', 'roles.id', '=', 'model_roles.'.$rolePivotKey)
                ->where('model_roles.model_type', User::class)
                ->whereIn('model_roles.'.$modelMorphKey, $userIds)
                ->where('roles.guard_name', 'web')
                ->whereIn('roles.name', self::CLINICAL_ROLES)
                ->select([
                    'model_roles.'.$modelMorphKey.' as user_id',
                    'roles.id as role_id',
                ])
                ->lockForUpdate()
                ->get()
                ->groupBy('user_id')
                ->map(static fn ($roles) => $roles
                    ->pluck('role_id')
                    ->map(static fn ($roleId): int => (int) $roleId)
                    ->unique()
                    ->values());

            $assignments = [];

            foreach ($membershipsWithoutRole as $membership) {
                $roleIds = $globalClinicalRoles->get($membership->user_id, collect());

                if ($roleIds->count() !== 1) {
                    $this->failClosed();
                }

                $assignments[(int) $membership->id] = (int) $roleIds->sole();
            }

            foreach ($assignments as $membershipId => $roleId) {
                DB::table('clinic_user')
                    ->where('id', $membershipId)
                    ->whereNull('role_id')
                    ->update(['role_id' => $roleId]);
            }
        });
    }

    public function down(): void
    {
        // Non-destructive: derived assignments cannot be safely distinguished from explicit ones.
    }

    private function ensureRequiredStructure(mixed $rolesTable, mixed $modelHasRolesTable): void
    {
        $requiredClinicUserColumns = ['clinic_id', 'user_id', 'role_id', 'membership_status'];

        if (! Schema::hasTable('clinic_user')
            || ! is_string($rolesTable)
            || $rolesTable === ''
            || ! is_string($modelHasRolesTable)
            || $modelHasRolesTable === ''
            || ! Schema::hasTable($rolesTable)
            || ! Schema::hasTable($modelHasRolesTable)) {
            $this->failClosed();
        }

        foreach ($requiredClinicUserColumns as $column) {
            if (! Schema::hasColumn('clinic_user', $column)) {
                $this->failClosed();
            }
        }
    }

    private function failClosed(): never
    {
        throw new RuntimeException('Clinic membership role backfill could not be completed.');
    }
};
