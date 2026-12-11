<?php

namespace App\Services;

use App\Exceptions\InvalidUserInvitationException;
use App\Models\Clinic;
use App\Models\ClinicMembership;
use App\Models\Doctor;
use App\Models\Specialty;
use App\Models\User;
use App\Models\UserInvitation;
use App\Models\UserInvitationClinic;
use App\Support\Identity\ClinicalInvitationRoles;
use App\Support\Identity\EmailNormalizer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

final class UserInvitationAcceptanceService
{
    private const DOCTOR_METADATA_FIELDS = [
        'specialty_id',
        'license_number',
        'doctor_phone',
        'consultation_fee',
        'doctor_status',
    ];

    public function __construct(private readonly BranchAccessProvisioner $branchAccess) {}

    public function acceptNew(int $invitationId, string $password, ?User $authenticatedUser = null): UserInvitation
    {
        [$accepted, $user] = DB::transaction(function () use ($invitationId, $password, $authenticatedUser): array {
            $invitation = $this->lockPendingInvitation($invitationId);

            if ($authenticatedUser !== null) {
                throw new InvalidUserInvitationException;
            }

            $email = EmailNormalizer::normalize($invitation->email);
            $existingUser = User::query()
                ->where('email', $email)
                ->lockForUpdate()
                ->first();

            if ($existingUser) {
                throw ValidationException::withMessages([
                    'invitation' => 'Ya existe una cuenta con este correo. Inicia sesión para continuar.',
                ]);
            }

            $context = $this->lockAssignmentContext($invitation);

            try {
                $user = User::query()->create([
                    'clinic_id' => $invitation->clinic_id,
                    'current_clinic_id' => $invitation->clinic_id,
                    'name' => $invitation->name,
                    'email' => $email,
                    'phone' => $invitation->phone,
                    'password' => Hash::make($password),
                    'status' => 'active',
                ]);
            } catch (QueryException $exception) {
                if ((string) $exception->getCode() === '23000') {
                    throw ValidationException::withMessages([
                        'invitation' => 'Ya existe una cuenta con este correo. Inicia sesión para continuar.',
                    ]);
                }

                throw $exception;
            }

            $user->syncRoles([$context['primary_role']]);
            $this->createMemberships($user, $context['assignments']);
            $this->provisionDoctor($user, $invitation, $context['primary_role']);
            $user->forceFill(['email_verified_at' => now()])->save();
            $accepted = $this->markAccepted($invitation, $user);

            return [$accepted, $user];
        });

        $this->auditAccepted($accepted, $user, false);

        return $accepted;
    }

    public function acceptExisting(int $invitationId, ?User $authenticatedUser): UserInvitation
    {
        [$accepted, $user, $wasEmailRace] = DB::transaction(function () use ($invitationId, $authenticatedUser): array {
            $invitation = $this->lockPendingInvitation($invitationId);
            $email = EmailNormalizer::normalize($invitation->email);
            $wasEmailRace = $invitation->existing_user_id === null;

            $candidate = $invitation->existing_user_id !== null
                ? User::query()->lockForUpdate()->find($invitation->existing_user_id)
                : User::query()->where('email', $email)->lockForUpdate()->first();

            if (! $authenticatedUser
                || ! $candidate
                || $candidate->status !== 'active'
                || $authenticatedUser->status !== 'active'
                || (int) $authenticatedUser->getKey() !== (int) $candidate->getKey()
                || EmailNormalizer::normalize($authenticatedUser->email) !== $email
                || EmailNormalizer::normalize($candidate->email) !== $email) {
                throw new InvalidUserInvitationException;
            }

            if ($invitation->existing_user_id !== null
                && (int) $invitation->existing_user_id !== (int) $candidate->getKey()) {
                throw new InvalidUserInvitationException;
            }

            $context = $this->lockAssignmentContext($invitation);
            $this->createMemberships($candidate, $context['assignments']);
            $this->provisionDoctor($candidate, $invitation, $context['primary_role']);
            $accepted = $this->markAccepted($invitation, $candidate);

            return [$accepted, $candidate, $wasEmailRace];
        });

        $this->auditAccepted($accepted, $user, true, $wasEmailRace);

        return $accepted;
    }

    private function lockPendingInvitation(int $invitationId): UserInvitation
    {
        $invitation = UserInvitation::query()
            ->lockForUpdate()
            ->find($invitationId);

        if (! $invitation?->isPending()) {
            throw new InvalidUserInvitationException;
        }

        return $invitation;
    }

    /**
     * @return array{
     *     assignments: Collection<int, UserInvitationClinic>,
     *     primary_role: Role
     * }
     */
    private function lockAssignmentContext(UserInvitation $invitation): array
    {
        $assignments = UserInvitationClinic::query()
            ->where('user_invitation_id', $invitation->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($assignments->isEmpty()) {
            throw new InvalidUserInvitationException;
        }

        $clinicIds = $assignments->pluck('clinic_id')->map(fn ($id): int => (int) $id)->unique()->values();
        $roleIds = $assignments->pluck('role_id')
            ->push($invitation->role_id)
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values();

        $clinics = Clinic::query()
            ->whereIn('id', $clinicIds)
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
        $roles = Role::query()
            ->whereIn('id', $roleIds)
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
        $primaryRole = $roles->get((int) $invitation->role_id);
        $primaryAssignment = $assignments->first(
            fn (UserInvitationClinic $assignment): bool => (int) $assignment->clinic_id === (int) $invitation->clinic_id,
        );

        if (! ClinicalInvitationRoles::allows($primaryRole)
            || ! $primaryAssignment
            || (int) $primaryAssignment->role_id !== (int) $invitation->role_id) {
            throw new InvalidUserInvitationException;
        }

        foreach ($assignments as $assignment) {
            $clinic = $clinics->get((int) $assignment->clinic_id);
            $role = $roles->get((int) $assignment->role_id);

            if ((int) $assignment->role_id !== (int) $invitation->role_id
                || ! $clinic
                || $clinic->status !== 'active'
                || ! ClinicalInvitationRoles::allows($role)) {
                throw new InvalidUserInvitationException;
            }
        }

        return [
            'assignments' => $assignments,
            'primary_role' => $primaryRole,
        ];
    }

    /** @param Collection<int, UserInvitationClinic> $assignments */
    private function createMemberships(User $user, Collection $assignments): void
    {
        $clinicIds = $assignments->pluck('clinic_id')->map(fn ($id): int => (int) $id)->all();
        $memberships = ClinicMembership::query()
            ->where('user_id', $user->id)
            ->whereIn('clinic_id', $clinicIds)
            ->lockForUpdate()
            ->get()
            ->keyBy('clinic_id');

        foreach ($assignments as $assignment) {
            $membership = $memberships->get((int) $assignment->clinic_id);

            if ($membership?->membership_status === 'active') {
                throw ValidationException::withMessages([
                    'invitation' => 'El usuario ya tiene acceso a esta clínica.',
                ]);
            }

            if ($membership?->membership_status === 'inactive') {
                throw ValidationException::withMessages([
                    'invitation' => 'El acceso a esta clínica debe ser reactivado por un administrador.',
                ]);
            }

            if ($membership) {
                throw ValidationException::withMessages([
                    'invitation' => 'El usuario ya tiene una asignación clínica pendiente.',
                ]);
            }
        }

        $timestamp = now();

        foreach ($assignments as $assignment) {
            DB::table('clinic_user')->insert([
                'clinic_id' => (int) $assignment->clinic_id,
                'user_id' => (int) $user->id,
                'role_id' => (int) $assignment->role_id,
                'membership_status' => 'active',
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
            $this->branchAccess->grantPrimaryAccess($user, (int) $assignment->clinic_id);
        }
    }

    private function provisionDoctor(User $user, UserInvitation $invitation, Role $primaryRole): void
    {
        if ($primaryRole->name !== 'medico') {
            if ($invitation->metadata !== null) {
                throw new InvalidUserInvitationException;
            }

            return;
        }

        $metadata = $invitation->metadata;

        if (! is_array($metadata) || array_diff(array_keys($metadata), self::DOCTOR_METADATA_FIELDS) !== []) {
            throw new InvalidUserInvitationException;
        }

        $doctorData = Validator::make($metadata, [
            'specialty_id' => ['nullable', 'integer'],
            'license_number' => ['nullable', 'string', 'max:255'],
            'doctor_phone' => ['nullable', 'string', 'max:30'],
            'consultation_fee' => ['required', 'numeric', 'min:0', 'max:999999.99'],
            'doctor_status' => ['required', Rule::in(['active', 'inactive'])],
        ])->validate();

        $existingDoctor = Doctor::query()
            ->where('user_id', $user->id)
            ->where('clinic_id', $invitation->clinic_id)
            ->lockForUpdate()
            ->first();

        if ($existingDoctor) {
            throw ValidationException::withMessages([
                'invitation' => 'Ya existe un perfil médico para este usuario en la clínica.',
            ]);
        }

        $specialtyId = $doctorData['specialty_id'] ?? null;

        if ($specialtyId !== null) {
            $specialty = Specialty::query()->lockForUpdate()->find($specialtyId);

            if (! $specialty || $specialty->status !== 'active') {
                throw ValidationException::withMessages([
                    'invitation' => 'La especialidad médica de la invitación ya no está disponible.',
                ]);
            }
        }

        $licenseNumber = $doctorData['license_number'] ?? null;

        if ($licenseNumber !== null
            && Doctor::query()->where('license_number', $licenseNumber)->lockForUpdate()->exists()) {
            throw ValidationException::withMessages([
                'invitation' => 'El número de licencia médica ya está registrado.',
            ]);
        }

        Doctor::query()->create([
            'clinic_id' => $invitation->clinic_id,
            'user_id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'specialty_id' => $specialtyId,
            'license_number' => $licenseNumber,
            'phone' => $doctorData['doctor_phone'] ?? null,
            'consultation_fee' => $doctorData['consultation_fee'],
            'status' => $doctorData['doctor_status'],
        ]);
    }

    private function markAccepted(UserInvitation $invitation, User $user): UserInvitation
    {
        $invitation->forceFill([
            'existing_user_id' => $user->id,
            'accepted_at' => now(),
        ])->save();
        $invitation->clinicAssignments()->update(['pending_key' => null]);

        return $invitation->fresh(['clinic', 'role', 'clinicAssignments.role']);
    }

    private function auditAccepted(
        UserInvitation $invitation,
        User $user,
        bool $existingUser,
        bool $emailRace = false,
    ): void {
        AuditLogger::log('identity.invitation_accepted', 'identity', $invitation, [], [
            'invitation_id' => $invitation->id,
            'user_id' => $user->id,
            'clinic_id' => $invitation->clinic_id,
            'clinic_ids' => $invitation->clinicAssignments->pluck('clinic_id')->map(fn ($id): int => (int) $id)->all(),
            'roles' => $invitation->clinicAssignments->map(fn (UserInvitationClinic $assignment): string => (string) $assignment->role?->name)->all(),
            'existing_user' => $existingUser,
            'email_race' => $emailRace,
            'result' => 'accepted',
        ], 'Invitación de usuario aceptada.');
    }
}
