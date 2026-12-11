<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Clinic;
use App\Models\ClinicMembership;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class BranchAccessProvisioner
{
    public function __construct(private readonly PrimaryBranchService $primaryBranches) {}

    public function grantPrimaryAccess(User|int $user, Clinic|int $clinic): ?Branch
    {
        $userId = $user instanceof User ? (int) $user->getKey() : $user;
        $clinicId = $clinic instanceof Clinic ? (int) $clinic->getKey() : $clinic;

        $membership = ClinicMembership::query()
            ->with(['clinic', 'user'])
            ->where('user_id', $userId)
            ->where('clinic_id', $clinicId)
            ->where('membership_status', 'active')
            ->whereNotNull('role_id')
            ->whereHas('role', fn ($query) => $query
                ->where('guard_name', 'web')
                ->where('name', '!=', 'super_admin'))
            ->whereDoesntHave('user.roles', fn ($query) => $query
                ->where('name', 'super_admin')
                ->where('guard_name', 'web'))
            ->first();

        if (! $membership || ! $membership->clinic || ! $membership->user) {
            return null;
        }

        $branch = $this->primaryBranches->ensureForClinic($membership->clinic);
        $access = DB::table('branch_user')
            ->where('branch_id', $branch->id)
            ->where('user_id', $userId);

        if ($access->exists()) {
            return $branch;
        }

        try {
            DB::table('branch_user')->insert([
                'branch_id' => $branch->id,
                'clinic_id' => $clinicId,
                'user_id' => $userId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (QueryException $exception) {
            if (! $access->exists()) {
                throw $exception;
            }
        }

        if (! $access->exists()) {
            throw new RuntimeException('Primary branch access could not be provisioned.');
        }

        return $branch;
    }

    /**
     * Synchronize active Branch assignments for one Clinic without touching
     * assignments in other Clinics or assignments outside the actor's Branch scope.
     *
     * @param  array<int, int|string>  $branchIds
     * @param  User  $actor  Administrator whose Branch scope limits this mutation.
     * @return array{old: array<int, int>, new: array<int, int>, previous_current_branch_id: ?int, current_branch_id: ?int}
     */
    public function syncAccess(User $user, Clinic $clinic, array $branchIds, User $actor): array
    {
        $requestedBranchIds = array_values(array_unique(array_map('intval', $branchIds)));

        $membership = ClinicMembership::query()
            ->where('user_id', $user->id)
            ->where('clinic_id', $clinic->id)
            ->whereIn('membership_status', ['active', 'inactive'])
            ->whereNotNull('role_id')
            ->whereHas('clinic', fn ($query) => $query->where('status', 'active'))
            ->whereHas('role', fn ($query) => $query->where('guard_name', 'web'))
            ->lockForUpdate()
            ->first();

        if (! $membership) {
            throw ValidationException::withMessages([
                'branch_ids' => 'No se puede asignar sucursales sin una membresía válida en la organización.',
            ]);
        }

        $actorMembership = ClinicMembership::query()
            ->where('user_id', $actor->id)
            ->where('clinic_id', $clinic->id)
            ->where('membership_status', 'active')
            ->whereNotNull('role_id')
            ->whereHas('clinic', fn ($query) => $query->where('status', 'active'))
            ->whereHas('role', fn ($query) => $query
                ->where('guard_name', 'web')
                ->whereHas('permissions', fn ($permission) => $permission->where('name', 'users.update')->where('guard_name', 'web')))
            ->lockForUpdate()
            ->first();

        if ($actor->status !== 'active'
            || (int) $actor->current_clinic_id !== (int) $clinic->id
            || ! $actorMembership) {
            throw ValidationException::withMessages([
                'branch_ids' => 'Las sucursales seleccionadas no están disponibles en la organización activa.',
            ]);
        }

        $manageableBranchIds = DB::table('branch_user')
            ->join('branches', function ($join): void {
                $join->on('branches.id', '=', 'branch_user.branch_id')
                    ->on('branches.clinic_id', '=', 'branch_user.clinic_id');
            })
            ->where('branch_user.clinic_id', $clinic->id)
            ->where('branch_user.user_id', $actor->id)
            ->where('branches.status', 'active')
            ->orderBy('branch_user.branch_id')
            ->lockForUpdate()
            ->pluck('branch_user.branch_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if (array_diff($requestedBranchIds, $manageableBranchIds) !== []) {
            throw ValidationException::withMessages([
                'branch_ids' => 'Las sucursales seleccionadas no están disponibles en la organización activa.',
            ]);
        }

        $branches = Branch::query()
            ->where('clinic_id', $clinic->id)
            ->where('status', 'active')
            ->whereIn('id', $requestedBranchIds)
            ->orderByDesc('is_primary')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'clinic_id', 'status', 'is_primary']);
        $validatedBranchIds = $branches->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if (count($validatedBranchIds) !== count($requestedBranchIds)) {
            throw ValidationException::withMessages([
                'branch_ids' => 'Las sucursales seleccionadas no están disponibles en la organización activa.',
            ]);
        }

        $oldBranchIds = DB::table('branch_user')
            ->where('clinic_id', $clinic->id)
            ->where('user_id', $user->id)
            ->orderBy('branch_id')
            ->lockForUpdate()
            ->pluck('branch_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $protectedBranchIds = array_values(array_diff($oldBranchIds, $manageableBranchIds));
        $desiredBranchIds = array_values(array_unique([...$validatedBranchIds, ...$protectedBranchIds]));
        sort($desiredBranchIds);

        $delete = DB::table('branch_user')
            ->where('clinic_id', $clinic->id)
            ->where('user_id', $user->id);

        if ($desiredBranchIds !== []) {
            $delete->whereNotIn('branch_id', $desiredBranchIds);
        }

        $delete->delete();

        $missingBranchIds = array_values(array_diff($desiredBranchIds, $oldBranchIds));
        foreach ($missingBranchIds as $branchId) {
            DB::table('branch_user')->insert([
                'branch_id' => $branchId,
                'clinic_id' => $clinic->id,
                'user_id' => $user->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $previousCurrentBranchId = $user->current_branch_id !== null
            ? (int) $user->current_branch_id
            : null;
        $currentBranchId = $previousCurrentBranchId;

        if ((int) $user->current_clinic_id === (int) $clinic->id) {
            $availableBranchIds = $membership->membership_status === 'active'
                ? Branch::query()
                    ->where('clinic_id', $clinic->id)
                    ->where('status', 'active')
                    ->whereExists(fn ($query) => $query
                        ->selectRaw('1')
                        ->from('branch_user')
                        ->whereColumn('branch_user.branch_id', 'branches.id')
                        ->where('branch_user.clinic_id', $clinic->id)
                        ->where('branch_user.user_id', $user->id))
                    ->orderByDesc('is_primary')
                    ->orderBy('id')
                    ->pluck('id')
                    ->map(fn ($id): int => (int) $id)
                    ->all()
                : [];
            $currentBranchId = in_array($previousCurrentBranchId, $availableBranchIds, true)
                ? $previousCurrentBranchId
                : ($availableBranchIds[0] ?? null);

            if ($previousCurrentBranchId !== $currentBranchId) {
                $user->forceFill(['current_branch_id' => $currentBranchId])->saveQuietly();
                $user->forceFill(['current_branch_id' => $currentBranchId]);
            }
        }

        $newBranchIds = DB::table('branch_user')
            ->where('clinic_id', $clinic->id)
            ->where('user_id', $user->id)
            ->orderBy('branch_id')
            ->pluck('branch_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return [
            'old' => $oldBranchIds,
            'new' => $newBranchIds,
            'previous_current_branch_id' => $previousCurrentBranchId,
            'current_branch_id' => $currentBranchId,
        ];
    }
}
