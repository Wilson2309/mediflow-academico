<?php

namespace App\Http\Controllers;

use App\Models\Clinic;
use App\Models\ClinicMembership;
use App\Services\AuditLogger;
use App\Services\BranchAccessResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SwitchClinicController extends Controller
{
    public function __construct(private readonly BranchAccessResolver $branchAccess) {}

    public function __invoke(Request $request, Clinic $clinic): RedirectResponse
    {
        $user = $request->user();

        abort_unless($user?->status === 'active', 403, 'No tienes acceso a esta clinica.');

        return DB::transaction(function () use ($user, $clinic): RedirectResponse {
            $lockedUser = $user->newQuery()->lockForUpdate()->findOrFail($user->id);
            $membership = ClinicMembership::query()
                ->with(['role', 'clinic'])
                ->where('user_id', $lockedUser->id)
                ->where('clinic_id', $clinic->id)
                ->where('membership_status', 'active')
                ->whereNotNull('role_id')
                ->whereHas('role', fn ($query) => $query->where('guard_name', 'web'))
                ->whereHas('clinic', fn ($query) => $query->where('status', 'active'))
                ->lockForUpdate()
                ->first();

            abort_unless(
                $membership
                && $membership->user_id === $lockedUser->id
                && $membership->clinic_id === $clinic->id
                && $membership->membership_status === 'active'
                && $membership->role_id !== null
                && $membership->role !== null
                && $membership->role->guard_name === 'web'
                && $membership->clinic !== null
                && $membership->clinic->id === $clinic->id
                && $membership->clinic->status === 'active',
                403,
                'No tienes acceso a esta clinica.'
            );

            $previousClinicId = $lockedUser->current_clinic_id;
            $previousBranchId = $lockedUser->current_branch_id;
            $lockedUser->forceFill([
                'current_clinic_id' => $clinic->id,
                'current_branch_id' => null,
            ])->saveQuietly();
            $currentBranch = $this->branchAccess->reconcileCurrentBranch($lockedUser, $clinic);
            $user->forceFill([
                'current_clinic_id' => $clinic->id,
                'current_branch_id' => $currentBranch?->id,
            ]);

            $audit = AuditLogger::log('clinic.switched', 'clinics', $clinic, [], [
                'clinic_id' => $clinic->id,
                'previous_clinic_id' => $previousClinicId,
                'new_clinic_id' => $clinic->id,
                'previous_branch_id' => $previousBranchId,
                'current_branch_id' => $currentBranch?->id,
                'user_id' => $lockedUser->id,
            ], 'Cambio de organización activa.');

            if (! $audit) {
                throw new RuntimeException('Clinic context switch audit could not be persisted.');
            }

            return redirect()->route('dashboard')->with('success', 'Cambiaste a: '.$clinic->name);
        });
    }
}
