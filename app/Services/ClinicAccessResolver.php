<?php

namespace App\Services;

use App\Models\ClinicMembership;
use App\Models\User;

final class ClinicAccessResolver
{
    public function resolve(User $user): ?ClinicMembership
    {
        if ($user->status !== 'active') {
            return null;
        }

        $memberships = ClinicMembership::query()
            ->where('user_id', $user->id)
            ->where('membership_status', 'active')
            ->whereNotNull('role_id')
            ->whereHas('clinic', fn ($query) => $query->where('status', 'active'))
            ->whereHas('role', fn ($query) => $query->where('guard_name', 'web'))
            ->with(['clinic', 'role.permissions']);

        if ($user->current_clinic_id !== null) {
            $currentMembership = (clone $memberships)
                ->where('clinic_id', $user->current_clinic_id)
                ->first();

            if ($currentMembership) {
                return $currentMembership;
            }
        }

        $fallbackMembership = $memberships->orderBy('clinic_id')->first();

        if ($fallbackMembership
            && (int) $user->current_clinic_id !== (int) $fallbackMembership->clinic_id) {
            $updates = [
                'current_clinic_id' => $fallbackMembership->clinic_id,
                'current_branch_id' => null,
            ];

            if (! $user->clinic_id) {
                $updates['clinic_id'] = $fallbackMembership->clinic_id;
            }

            $user->forceFill($updates)->saveQuietly();
            $user->forceFill($updates);
        }

        return $fallbackMembership;
    }

    public function allows(User $user, string $permission): bool
    {
        $membership = $this->resolve($user);

        if (! $membership || ! $membership->role || $membership->role->guard_name !== 'web') {
            return false;
        }

        return $membership->role->permissions
            ->contains(fn ($rolePermission) => $rolePermission->guard_name === 'web' && $rolePermission->name === $permission);
    }
}
