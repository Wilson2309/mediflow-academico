<?php

namespace App\Http\Controllers;

use App\Services\AuditLogger;
use App\Services\BranchAccessResolver;
use App\Services\ClinicAccessResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class SwitchBranchController extends Controller
{
    public function __construct(
        private readonly ClinicAccessResolver $clinicAccess,
        private readonly BranchAccessResolver $branchAccess,
    ) {}

    public function __invoke(Request $request): RedirectResponse
    {
        $user = $request->user();
        $branchId = filter_var($request->input('branch_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        abort_unless($user?->status === 'active' && $branchId !== false, 404);

        return DB::transaction(function () use ($user, $branchId): RedirectResponse {
            $lockedUser = $user->newQuery()->lockForUpdate()->findOrFail($user->id);
            $membership = $this->clinicAccess->resolve($lockedUser);
            $clinic = $membership?->clinic;

            abort_unless($clinic !== null, 404);

            $resolvedBranch = $this->branchAccess->resolveById(
                $lockedUser,
                $clinic,
                (int) $branchId,
            );

            // Missing, foreign, inactive and unassigned Branches share one response.
            abort_unless($resolvedBranch !== null, 404);

            $previousBranchId = $lockedUser->current_branch_id;
            $lockedUser->forceFill(['current_branch_id' => $resolvedBranch->id])->saveQuietly();
            $user->forceFill(['current_branch_id' => $resolvedBranch->id]);

            $audit = AuditLogger::log(
                'branch.context_switched',
                'branches',
                $resolvedBranch,
                [
                    'clinic_id' => $clinic->id,
                    'current_branch_id' => $previousBranchId,
                ],
                [
                    'clinic_id' => $clinic->id,
                    'current_branch_id' => $resolvedBranch->id,
                ],
                'Cambio de sucursal activa.',
            );

            if (! $audit) {
                throw new RuntimeException('Branch context switch audit could not be persisted.');
            }

            return redirect()
                ->route('dashboard')
                ->with('success', 'Sucursal activa: '.$resolvedBranch->name);
        });
    }
}
