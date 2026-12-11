<?php

namespace App\Support\Identity;

use App\Models\User;

final class MfaPolicy
{
    public function requiresMfa(User $user): bool
    {
        if ($user->hasRole('super_admin', 'web')) {
            return true;
        }

        return $user->memberships()
            ->where('membership_status', 'active')
            ->whereNotNull('role_id')
            ->whereHas('clinic', fn ($query) => $query->where('status', 'active'))
            ->whereHas('role', fn ($query) => $query
                ->where('guard_name', 'web')
                ->whereIn('name', ClinicalInvitationRoles::NAMES))
            ->exists();
    }
}
