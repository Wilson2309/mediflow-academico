<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Clinic;
use App\Models\ClinicMembership;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final class BranchAccessResolver
{
    public function __construct(private readonly ClinicAccessResolver $clinicAccess) {}

    /**
     * @return array{currentBranch: ?Branch, availableBranches: Collection<int, Branch>}
     */
    public function resolveContext(
        User $user,
        Clinic $clinic,
        ?ClinicMembership $resolvedMembership = null
    ): array {
        if (! $this->activeMembershipMatches($user, $clinic, $resolvedMembership)) {
            return [
                'currentBranch' => null,
                'availableBranches' => (new Branch)->newCollection(),
            ];
        }

        $branches = $this->authorizedBranchesQuery($user, $clinic)->get();
        $currentBranch = $user->current_branch_id !== null
            ? $branches->first(fn (Branch $branch): bool => (int) $branch->id === (int) $user->current_branch_id)
            : null;
        $currentBranch ??= $branches->first();

        return [
            'currentBranch' => $currentBranch,
            'availableBranches' => $branches,
        ];
    }

    /** @return Collection<int, Branch> */
    public function accessibleBranches(User $user, Clinic $clinic): Collection
    {
        if (! $this->activeMembershipMatches($user, $clinic)) {
            return (new Branch)->newCollection();
        }

        return $this->authorizedBranchesQuery($user, $clinic)->get();
    }

    public function resolveCurrentBranch(User $user, Clinic $clinic): ?Branch
    {
        return $this->resolveContext($user, $clinic)['currentBranch'];
    }

    public function reconcileCurrentBranch(User $user, Clinic $clinic): ?Branch
    {
        if ((int) $user->current_clinic_id !== (int) $clinic->id) {
            return null;
        }

        $currentBranch = $this->resolveCurrentBranch($user, $clinic);

        $this->persistCurrentBranch($user, $currentBranch);

        return $currentBranch;
    }

    public function resolveById(User $user, Clinic $clinic, int $branchId): ?Branch
    {
        if (! $this->activeMembershipMatches($user, $clinic)) {
            return null;
        }

        return Branch::query()
            ->where('clinic_id', $clinic->id)
            ->where('status', 'active')
            ->whereKey($branchId)
            ->whereExists(fn ($query) => $query
                ->selectRaw('1')
                ->from('branch_user')
                ->whereColumn('branch_user.branch_id', 'branches.id')
                ->where('branch_user.clinic_id', $clinic->id)
                ->where('branch_user.user_id', $user->id))
            ->first();
    }

    public function canAccess(User $user, Clinic $clinic, Branch $branch): bool
    {
        if (! $this->activeMembershipMatches($user, $clinic)
            || (int) $branch->clinic_id !== (int) $clinic->id
            || $branch->status !== 'active') {
            return false;
        }

        return DB::table('branch_user')
            ->where('branch_id', $branch->id)
            ->where('clinic_id', $clinic->id)
            ->where('user_id', $user->id)
            ->exists();
    }

    private function activeMembershipMatches(
        User $user,
        Clinic $clinic,
        ?ClinicMembership $resolvedMembership = null
    ): bool {
        $membership = $resolvedMembership ?? $this->clinicAccess->resolve($user);

        return $user->status === 'active'
            && (int) $user->current_clinic_id === (int) $clinic->id
            && $membership instanceof ClinicMembership
            && (int) $membership->user_id === (int) $user->id
            && (int) $membership->clinic_id === (int) $clinic->id
            && $membership->membership_status === 'active'
            && $membership->role_id !== null
            && $membership->role?->guard_name === 'web'
            && (int) $membership->clinic?->id === (int) $clinic->id
            && $membership->clinic?->status === 'active';
    }

    private function authorizedBranchesQuery(User $user, Clinic $clinic): Builder
    {
        return Branch::query()
            ->where('clinic_id', $clinic->id)
            ->where('status', 'active')
            ->whereExists(fn ($query) => $query
                ->selectRaw('1')
                ->from('branch_user')
                ->whereColumn('branch_user.branch_id', 'branches.id')
                ->where('branch_user.clinic_id', $clinic->id)
                ->where('branch_user.user_id', $user->id))
            ->orderByDesc('is_primary')
            ->orderBy('id');
    }

    private function persistCurrentBranch(User $user, ?Branch $branch): void
    {
        $branchId = $branch?->getKey() !== null ? (int) $branch->getKey() : null;
        $currentBranchId = $user->current_branch_id !== null ? (int) $user->current_branch_id : null;

        if ($currentBranchId === $branchId) {
            return;
        }

        $user->forceFill(['current_branch_id' => $branchId])->saveQuietly();
        $user->forceFill(['current_branch_id' => $branchId]);
    }
}
