<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesClinic;
use App\Http\Requests\UpdateUserRequest;
use App\Models\Clinic;
use App\Models\ClinicMembership;
use App\Models\Doctor;
use App\Models\Prescription;
use App\Models\Specialty;
use App\Models\User;
use App\Models\UserInvitation;
use App\Services\AuditLogger;
use App\Services\BranchAccessProvisioner;
use App\Services\BranchAccessResolver;
use App\Support\ControlledResponse;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    use ResolvesClinic;

    public function __construct(
        private readonly BranchAccessProvisioner $branchAccess,
        private readonly BranchAccessResolver $branchAccessResolver,
    ) {}

    private const ROLES = [
        'administrador' => 'Administrador',
        'medico' => 'Médico',
        'recepcionista' => 'Recepcionista',
        'caja_finanzas' => 'Caja / Finanzas',
    ];

    public function index(Request $request): View
    {
        $clinicId = $this->clinicId();
        $search = trim((string) $request->query('search'));
        $role = $request->query('role');
        $status = $request->query('status');

        $users = User::query()
            ->with(['clinic', 'clinics', 'memberships' => fn ($query) => $query
                ->where('clinic_id', $clinicId)
                ->whereIn('membership_status', ['active', 'inactive'])
                ->with(['role', 'clinic'])])
            ->whereHas('memberships', fn ($query) => $query
                ->where('clinic_id', $clinicId)
                ->whereIn('membership_status', ['active', 'inactive'])
                ->whereHas('clinic', fn ($query) => $query->where('status', 'active')))
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                });
            })
            ->when(array_key_exists((string) $role, self::ROLES), fn ($query) => $query->whereHas('memberships', fn ($query) => $query
                ->where('clinic_id', $clinicId)
                ->whereIn('membership_status', ['active', 'inactive'])
                ->whereHas('role', fn ($query) => $query
                    ->where('name', $role)
                    ->where('guard_name', 'web'))))
            ->when(in_array($status, ['active', 'inactive'], true), fn ($query) => $query
                ->whereHas('memberships', fn ($query) => $query
                    ->where('clinic_id', $clinicId)
                    ->where('membership_status', $status)))
            ->latest()
            ->paginate(10)
            ->withQueryString();

        $openInvitations = UserInvitation::query()
            ->with(['role', 'clinicAssignments.clinic'])
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->whereHas('clinicAssignments', fn ($query) => $query->where('clinic_id', $clinicId))
            ->latest()
            ->get();
        $activeMembership = ClinicMembership::query()
            ->with('role.permissions')
            ->where('user_id', $request->user()->id)
            ->where('clinic_id', $clinicId)
            ->where('membership_status', 'active')
            ->first();

        return view('users.index', [
            'users' => $users,
            'openInvitations' => $openInvitations,
            'activeClinicId' => $clinicId,
            'activeClinic' => Clinic::query()->findOrFail($clinicId),
            'canCreateUsers' => $activeMembership?->role?->hasPermissionTo('users.create') ?? false,
            'roles' => $this->roleOptions(),
            'search' => $search,
            'role' => $role,
            'status' => $status,
        ]);
    }

    public function create(): View
    {
        $clinicId = $this->clinicId();

        return view('users.create', [
            'activeClinic' => Clinic::query()->findOrFail($clinicId),
            'roles' => $this->roleOptions(),
            'specialties' => $this->availableSpecialties(),
            'availableClinics' => $this->manageableClinics('users.create'),
        ]);
    }

    public function show(User $user): View
    {
        $clinicId = $this->clinicId();
        $membership = $this->membershipInClinic($user, $clinicId);

        return view('users.show', [
            'managedUser' => $user->load(['clinic', 'roles']),
            'managedDoctor' => $user->doctors()->where('clinic_id', $clinicId)->with('specialty')->first(),
            'managedMembership' => $membership,
            'roles' => self::ROLES,
        ]);
    }

    public function edit(User $user): View
    {
        $clinicId = $this->clinicId();
        $membership = $this->membershipInClinic($user, $clinicId);
        $doctor = Doctor::query()
            ->where('user_id', $user->id)
            ->where('clinic_id', $clinicId)
            ->first();
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);
        $availableBranches = $this->branchAccessResolver
            ->accessibleBranches($actor, $membership->clinic);
        $assignedBranchIds = DB::table('branch_user')
            ->where('clinic_id', $clinicId)
            ->where('user_id', $user->id)
            ->whereIn('branch_id', $availableBranches->modelKeys())
            ->pluck('branch_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return view('users.edit', [
            'managedUser' => $user->load('clinics'),
            'managedMembership' => $membership,
            'managedDoctor' => $doctor,
            'roles' => $this->roleOptions(),
            'specialties' => $this->availableSpecialties($doctor?->specialty_id),
            'availableClinics' => $this->manageableClinics('users.create'),
            'availableBranches' => $availableBranches,
            'assignedBranchIds' => $assignedBranchIds,
        ]);
    }

    public function update(UpdateUserRequest $request, User $user): RedirectResponse
    {
        $clinicId = $this->clinicId();
        $validated = $request->validated();
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $role = $this->ensureRole($validated['role']);

        $membershipStatus = DB::transaction(function () use ($user, $validated, $clinicId, $role, $actor): string {
            $context = $this->lockClinicMembershipMutationContext($clinicId, (int) $user->getKey(), false);
            $lockedUser = $context['user'];
            $lockedMembership = $context['membership'];
            $memberships = $context['memberships'];

            $currentRole = $lockedMembership->role?->name;
            $this->protectPrimaryAdministrator($lockedUser, $validated);

            if ($context['target_is_administrator'] && $context['other_valid_administrator_count'] === 0) {
                $errors = [];

                if ($validated['role'] !== 'administrador') {
                    $errors['role'] = 'No puedes cambiar el rol del último administrador de la clínica.';
                }

                if ($validated['membership_status'] === 'inactive') {
                    $errors['membership_status'] = 'No puedes inactivar al último administrador activo de la clínica.';
                }

                if ($errors !== []) {
                    throw ValidationException::withMessages($errors);
                }
            }

            if (isset($validated['clinic_ids'])) {
                $clinicIds = array_values(array_unique(array_map('intval', $validated['clinic_ids'])));
                $clinicIds[] = $clinicId;
                $clinicIds = array_values(array_unique($clinicIds));

                $existingClinicIds = $memberships
                    ->pluck('clinic_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                $missingClinicIds = array_values(array_diff($clinicIds, $existingClinicIds));
                $this->ensureAllowedClinicAssignments($missingClinicIds, 'users.create');

                foreach ($missingClinicIds as $missingClinicId) {
                    $lockedUser->clinics()->attach((int) $missingClinicId, [
                        'role_id' => $role->id,
                        'membership_status' => 'active',
                    ]);
                    $this->branchAccess->grantPrimaryAccess($lockedUser, (int) $missingClinicId);
                }
            }

            $old = [
                'clinic_id' => $clinicId,
                'role' => $currentRole,
                'membership_status' => $lockedMembership->membership_status,
            ];

            $lockedMembership->forceFill([
                'role_id' => $role->id,
                'membership_status' => $validated['membership_status'],
            ])->save();

            if ($lockedMembership->membership_status !== 'active'
                && (int) $lockedUser->current_clinic_id === $clinicId
                && $lockedUser->current_branch_id !== null) {
                $lockedUser->forceFill(['current_branch_id' => null])->saveQuietly();
            }

            $branchChanges = array_key_exists('branch_ids', $validated)
                ? $this->branchAccess->syncAccess(
                    $lockedUser,
                    $lockedMembership->clinic,
                    $validated['branch_ids'],
                    $actor,
                )
                : null;

            // Account role and status do not mutate the professional domain.
            $new = [
                'clinic_id' => $clinicId,
                'role' => $role->name,
                'membership_status' => $lockedMembership->membership_status,
            ];
            $action = $old['membership_status'] !== $new['membership_status']
                ? ($new['membership_status'] === 'active'
                    ? 'user.membership_reactivated'
                    : 'user.membership_deactivated')
                : ($old['role'] !== $new['role'] ? 'user.role_changed' : 'user.membership_updated');
            $audit = AuditLogger::log(
                $action,
                'users',
                $lockedUser,
                $old,
                $new,
                'Membresía clínica del usuario actualizada.',
            );

            if (! $audit) {
                throw new \RuntimeException('User membership update audit could not be persisted.');
            }

            if ($branchChanges !== null
                && ($branchChanges['old'] !== $branchChanges['new']
                    || $branchChanges['previous_current_branch_id'] !== $branchChanges['current_branch_id'])) {
                $branchAudit = AuditLogger::log(
                    'user.branch_access_updated',
                    'users',
                    $lockedUser,
                    [
                        'clinic_id' => $clinicId,
                        'branch_ids' => $branchChanges['old'],
                        'current_branch_id' => $branchChanges['previous_current_branch_id'],
                    ],
                    [
                        'clinic_id' => $clinicId,
                        'branch_ids' => $branchChanges['new'],
                        'current_branch_id' => $branchChanges['current_branch_id'],
                    ],
                    'Acceso del usuario a sucursales actualizado.',
                );

                if (! $branchAudit) {
                    throw new \RuntimeException('User branch access update audit could not be persisted.');
                }
            }

            return $lockedMembership->membership_status;
        });

        if ($membershipStatus === 'inactive') {
            return redirect()->route('users.index')->with('success', 'Acceso del usuario a la clínica inactivado correctamente.');
        }

        return redirect()->route('users.show', $user)->with('success', 'Usuario actualizado correctamente.');
    }

    public function destroy(Request $request, User $user): RedirectResponse|JsonResponse
    {
        $clinicId = $this->clinicId();

        $outcome = DB::transaction(function () use ($user, $clinicId): string {
            $context = $this->lockClinicMembershipMutationContext($clinicId, (int) $user->getKey());
            $lockedUser = $context['user'];
            $activeMembership = $context['membership'];
            $memberships = $context['memberships'];

            if ((int) $lockedUser->id === (int) auth()->id()) {
                throw ValidationException::withMessages(['user' => 'No puedes eliminar tu propio usuario.']);
            }

            if ($this->isPrimaryAdministrator($lockedUser)) {
                throw ValidationException::withMessages(['user' => 'El administrador principal de MediFlow no puede eliminarse.']);
            }

            if ($context['target_is_administrator']
                && $context['other_valid_administrator_count'] === 0) {
                throw ValidationException::withMessages([
                    'user' => 'No puedes eliminar al último administrador de la clínica.',
                ]);
            }

            $hasOtherMembership = $memberships->contains(
                fn (object $membership): bool => (int) $membership->clinic_id !== $clinicId,
            );

            if ($hasOtherMembership) {
                $replacementClinicId = $memberships
                    ->filter(fn (ClinicMembership $membership): bool => (int) $membership->clinic_id !== $clinicId
                        && $membership->membership_status === 'active'
                        && $membership->clinic?->status === 'active')
                    ->sortBy('clinic_id')
                    ->first()
                    ?->clinic_id;

                $activeMembership->forceFill(['membership_status' => 'inactive'])->save();

                if ($replacementClinicId) {
                    $clinicContext = [];

                    if ((int) $lockedUser->clinic_id === $clinicId) {
                        $clinicContext['clinic_id'] = $replacementClinicId;
                    }

                    if ((int) $lockedUser->current_clinic_id === $clinicId) {
                        $clinicContext['current_clinic_id'] = $replacementClinicId;
                        $clinicContext['current_branch_id'] = null;
                    }

                    if ($clinicContext !== []) {
                        $lockedUser->forceFill($clinicContext)->saveQuietly();
                    }
                }

                $audit = AuditLogger::log(
                    'user.membership_deactivated',
                    'users',
                    $lockedUser,
                    [
                        'clinic_id' => $clinicId,
                        'membership_status' => 'active',
                    ],
                    [
                        'clinic_id' => $clinicId,
                        'membership_status' => 'inactive',
                        'replacement_clinic_id' => $replacementClinicId,
                    ],
                    'Acceso del usuario a la clinica desactivado.',
                );

                if (! $audit) {
                    throw new \RuntimeException('User membership deactivation audit could not be persisted.');
                }

                return 'membership_deactivated';
            }

            $hasSignatureAttribution = Prescription::query()
                ->where('signed_by_user_id', $lockedUser->id)
                ->lockForUpdate()
                ->first(['id']) !== null;

            if ($hasSignatureAttribution) {
                AuditLogger::log(
                    'user.delete_denied',
                    'users',
                    $lockedUser,
                    [],
                    ['result' => 'denied', 'reason_code' => 'signature_attribution'],
                    'Eliminación de usuario denegada.',
                );

                return 'blocked';
            }

            $audit = AuditLogger::log(
                'user.deleted',
                'users',
                $lockedUser,
                [
                    'status' => $lockedUser->status,
                    'role' => $activeMembership->role?->name,
                ],
                [],
                'Usuario eliminado.',
            );

            if (! $audit) {
                throw new \RuntimeException('User delete audit could not be persisted.');
            }

            $lockedUser->delete();

            return 'deleted';
        });

        if ($outcome === 'blocked') {
            if ($request->expectsJson()) {
                return ControlledResponse::jsonError(409, 'USER_REQUIRES_DEACTIVATION');
            }

            return back()->with('error', 'El usuario no puede eliminarse. Inactívelo para conservar la trazabilidad.');
        }

        if ($request->expectsJson()) {
            return ControlledResponse::jsonSuccess('OPERATION_COMPLETED');
        }

        if ($outcome === 'membership_deactivated') {
            return redirect()->route('users.index')->with('success', 'Acceso del usuario a la clinica desactivado correctamente.');
        }

        return redirect()->route('users.index')->with('success', 'Usuario eliminado correctamente.');
    }

    private function membershipInClinic(User $user, int $clinicId, bool $lockForUpdate = false): ClinicMembership
    {
        $query = ClinicMembership::query()
            ->with(['role', 'clinic'])
            ->where('user_id', $user->id)
            ->where('clinic_id', $clinicId)
            ->whereIn('membership_status', ['active', 'inactive'])
            ->whereHas('clinic', fn ($query) => $query->where('status', 'active'));

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $membership = $query->first();

        abort_unless($membership, 403);

        return $membership;
    }

    /** @return array<string, string> */
    private function roleOptions(): array
    {
        foreach (array_keys(self::ROLES) as $role) {
            $this->ensureRole($role);
        }

        return self::ROLES;
    }

    private function ensureRole(string $role): Role
    {
        return Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
    }

    /** @return Collection<int, Specialty> */
    private function availableSpecialties(?int $currentSpecialtyId = null): Collection
    {
        return Specialty::query()
            ->where(function ($query) use ($currentSpecialtyId) {
                $query->where('status', 'active')
                    ->when($currentSpecialtyId, fn ($query) => $query->orWhereKey($currentSpecialtyId));
            })
            ->orderBy('name')
            ->get();
    }

    /**
     * @return array{
     *     user: User,
     *     membership: ClinicMembership,
     *     memberships: Collection<int, ClinicMembership>,
     *     target_is_administrator: bool,
     *     other_valid_administrator_count: int
     * }
     */
    private function lockClinicMembershipMutationContext(
        int $clinicId,
        int $targetUserId,
        bool $requireActiveTarget = true,
    ): array {
        $administratorRoleId = Role::query()
            ->where('name', 'administrador')
            ->where('guard_name', 'web')
            ->value('id');

        $lockedMemberships = ClinicMembership::query()
            ->with([
                'clinic:id,status',
                'role:id,name,guard_name',
            ])
            ->where(function ($query) use ($clinicId, $targetUserId) {
                $query->where(function ($query) use ($clinicId) {
                    $query->where('clinic_id', $clinicId)
                        ->where('membership_status', 'active')
                        ->whereHas('clinic', fn ($query) => $query->where('status', 'active'));
                })->orWhere('user_id', $targetUserId);
            })
            ->orderBy('clinic_id')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'clinic_id', 'user_id', 'role_id', 'membership_status']);

        $targetMembership = $lockedMemberships->first(
            fn (ClinicMembership $membership): bool => (int) $membership->clinic_id === $clinicId
                && (int) $membership->user_id === $targetUserId,
        );

        abort_unless(
            $targetMembership
                && in_array($targetMembership->membership_status, ['active', 'inactive'], true)
                && (! $requireActiveTarget || $targetMembership->membership_status === 'active')
                && $targetMembership->clinic?->status === 'active',
            403,
        );

        $administratorMemberships = $lockedMemberships->filter(
            fn (ClinicMembership $membership): bool => (int) $membership->clinic_id === $clinicId
                && $membership->membership_status === 'active'
                && $membership->clinic?->status === 'active'
                && $administratorRoleId !== null
                && (int) $membership->role_id === (int) $administratorRoleId
                && $membership->role?->name === 'administrador'
                && $membership->role?->guard_name === 'web',
        );

        $candidateUserIds = $administratorMemberships
            ->pluck('user_id')
            ->push($targetUserId)
            ->map(fn ($userId): int => (int) $userId)
            ->unique()
            ->sort()
            ->values();

        $lockedUsers = User::query()
            ->whereIn('id', $candidateUserIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(fn (User $candidate): int => (int) $candidate->getKey());

        $lockedUser = $lockedUsers->get($targetUserId);

        if (! $lockedUser) {
            throw (new ModelNotFoundException)->setModel(User::class, [$targetUserId]);
        }

        $otherValidAdministratorCount = $administratorMemberships
            ->pluck('user_id')
            ->map(fn ($userId): int => (int) $userId)
            ->unique()
            ->reject(fn (int $userId): bool => $userId === $targetUserId)
            ->filter(fn (int $userId): bool => $lockedUsers->get($userId)?->status === 'active')
            ->count();

        return [
            'user' => $lockedUser,
            'membership' => $targetMembership,
            'memberships' => $lockedMemberships
                ->filter(fn (ClinicMembership $membership): bool => (int) $membership->user_id === $targetUserId)
                ->values(),
            'target_is_administrator' => $administratorMemberships->contains(
                fn (ClinicMembership $membership): bool => (int) $membership->user_id === $targetUserId,
            ),
            'other_valid_administrator_count' => $otherValidAdministratorCount,
        ];
    }

    /** @param array<string, mixed> $validated */
    private function protectPrimaryAdministrator(User $user, array $validated): void
    {
        if (! $this->isPrimaryAdministrator($user)) {
            return;
        }

        $errors = [];
        if ($validated['role'] !== 'administrador') {
            $errors['role'] = 'El administrador principal debe conservar su rol.';
        }
        if ($validated['membership_status'] !== 'active') {
            $errors['membership_status'] = 'El administrador principal debe mantener acceso activo en esta clínica.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function isPrimaryAdministrator(User $user): bool
    {
        return strtolower($user->email) === 'administracion-protegida@example.test';
    }

    /** @param array<int, int|string> $clinicIds */
    private function ensureAllowedClinicAssignments(array $clinicIds, string $permission): void
    {
        $clinicIds = array_values(array_unique(array_map('intval', $clinicIds)));
        $allowedClinicIds = $this->manageableClinicIds($permission);
        $invalidClinicIds = array_values(array_diff($clinicIds, $allowedClinicIds));

        if ($invalidClinicIds !== []) {
            throw ValidationException::withMessages([
                'clinic_ids' => 'No puedes asignar usuarios a clínicas que no administras.',
            ]);
        }
    }

    /** @return array<int, int> */
    private function manageableClinicIds(string $permission): array
    {
        return ClinicMembership::query()
            ->where('user_id', auth()->id())
            ->whereHas('user', fn ($query) => $query
                ->where('users.status', 'active'))
            ->where('membership_status', 'active')
            ->whereNotNull('role_id')
            ->whereHas('clinic', fn ($query) => $query->where('status', 'active'))
            ->whereHas('role', fn ($query) => $query
                ->where('guard_name', 'web')
                ->whereHas('permissions', fn ($query) => $query
                    ->where('guard_name', 'web')
                    ->where('name', $permission)))
            ->pluck('clinic_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function manageableClinics(string $permission): Collection
    {
        return Clinic::query()
            ->whereIn('id', $this->manageableClinicIds($permission))
            ->orderBy('name')
            ->get();
    }
}
