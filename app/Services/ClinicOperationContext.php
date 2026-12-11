<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Clinic;
use App\Models\ClinicMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Shared write order for professional configuration and appointment booking. */
final class ClinicOperationContext
{
    public function resolve(User $actor, string $permission, bool $lock = false): array
    {
        // Membership -> account -> Clinic -> permission -> grants -> Branches.
        $membership = ClinicMembership::where('user_id', $actor->id)
            ->where('clinic_id', $actor->current_clinic_id)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $fresh = User::whereKey($actor->id)->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail();
        abort_unless($fresh->status === 'active' && $fresh->current_clinic_id !== null
            && (int) $fresh->current_clinic_id === (int) $actor->current_clinic_id
            && $membership?->membership_status === 'active', 403);
        $clinic = Clinic::whereKey($membership->clinic_id)->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail();
        abort_unless($clinic->status === 'active', 403);
        $grant = DB::table('role_has_permissions')->join('roles', 'roles.id', '=', 'role_has_permissions.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->where('roles.id', $membership->role_id)->where('roles.guard_name', 'web')
            ->where('permissions.guard_name', 'web')->whereIn('permissions.name', explode('|', $permission))
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        abort_unless($grant, 403);
        if ($lock) {
            DB::table('branch_user')->where('user_id', $fresh->id)->where('clinic_id', $clinic->id)
                ->orderBy('branch_id')->lockForUpdate()->get();
            Branch::where('clinic_id', $clinic->id)->orderBy('id')->lockForUpdate()->get();
        }

        return [$fresh, $clinic, $membership];
    }
}
