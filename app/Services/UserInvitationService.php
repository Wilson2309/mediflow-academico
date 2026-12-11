<?php

namespace App\Services;

use App\Models\ClinicMembership;
use App\Models\User;
use App\Models\UserInvitation;
use App\Models\UserInvitationClinic;
use App\Notifications\UserInvitationNotification;
use App\Support\Identity\ClinicalInvitationRoles;
use App\Support\Identity\EmailNormalizer;
use App\Support\Identity\IssuedUserInvitation;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

final class UserInvitationService
{
    private const DOCTOR_METADATA_FIELDS = [
        'specialty_id',
        'license_number',
        'doctor_phone',
        'consultation_fee',
        'doctor_status',
    ];

    public function create(User $actor, array $attributes, array $clinicIds): IssuedUserInvitation
    {
        $email = EmailNormalizer::normalize($attributes['email'] ?? null);
        $clinicIds = $this->normalizeClinicIds($clinicIds);
        $primaryClinicId = $clinicIds[0] ?? null;

        if (! $primaryClinicId) {
            throw ValidationException::withMessages([
                'clinic_ids' => 'Debes seleccionar al menos una clínica válida.',
            ]);
        }

        $this->assertManageableClinics($actor, $clinicIds);
        $role = $this->resolveClinicalRole((string) ($attributes['role'] ?? ''));

        $issued = DB::transaction(function () use ($actor, $attributes, $clinicIds, $email, $primaryClinicId, $role): IssuedUserInvitation {
            $existingUser = User::query()
                ->where('email', $email)
                ->lockForUpdate()
                ->first();

            if ($existingUser?->status === 'inactive') {
                throw ValidationException::withMessages([
                    'email' => 'La cuenta existente está inactiva y requiere una reactivación administrativa explícita.',
                ]);
            }

            if ($existingUser) {
                $membership = ClinicMembership::query()
                    ->where('user_id', $existingUser->id)
                    ->whereIn('clinic_id', $clinicIds)
                    ->lockForUpdate()
                    ->orderByRaw("CASE membership_status WHEN 'active' THEN 1 WHEN 'inactive' THEN 2 ELSE 3 END")
                    ->first();

                if ($membership?->membership_status === 'active') {
                    throw ValidationException::withMessages([
                        'email' => 'El usuario ya tiene acceso a esta clínica.',
                    ]);
                }

                if ($membership?->membership_status === 'inactive') {
                    throw ValidationException::withMessages([
                        'email' => 'El usuario ya existe en esta clínica pero su acceso está inactivo.',
                    ]);
                }

                if ($membership) {
                    throw ValidationException::withMessages([
                        'email' => 'El usuario ya tiene una asignación clínica pendiente.',
                    ]);
                }
            }

            $pendingKeys = collect($clinicIds)
                ->map(fn (int $clinicId): string => $this->pendingKey($email, $clinicId))
                ->all();

            $conflictingAssignments = UserInvitationClinic::query()
                ->with('invitation')
                ->whereIn('pending_key', $pendingKeys)
                ->lockForUpdate()
                ->get();

            foreach ($conflictingAssignments as $assignment) {
                if ($assignment->invitation?->isPending()) {
                    throw ValidationException::withMessages([
                        'email' => 'Ya existe una invitación pendiente para este correo y clínica.',
                    ]);
                }

                $assignment->forceFill(['pending_key' => null])->save();
            }

            $rawToken = $this->generateRawToken();
            $invitation = UserInvitation::query()->create([
                'clinic_id' => $primaryClinicId,
                'role_id' => $role->id,
                'invited_by_user_id' => $actor->id,
                'existing_user_id' => $existingUser?->id,
                'name' => trim((string) $attributes['name']),
                'email' => $email,
                'phone' => $attributes['phone'] ?? null,
                'token_hash' => $this->tokenHash($rawToken),
                'expires_at' => now()->addHours($this->expirationHours()),
                'metadata' => $this->doctorMetadata($attributes, $role->name),
            ]);

            foreach ($clinicIds as $clinicId) {
                $invitation->clinicAssignments()->create([
                    'clinic_id' => $clinicId,
                    'role_id' => $role->id,
                    'pending_key' => $this->pendingKey($email, $clinicId),
                ]);
            }

            return new IssuedUserInvitation(
                $invitation->load(['role', 'clinic', 'clinicAssignments']),
                $rawToken,
            );
        });

        $this->audit('identity.invitation_created', $issued->invitation, 'created');
        $this->notifyAfterCommit($issued);

        return $issued;
    }

    public function resend(User $actor, UserInvitation $invitation): IssuedUserInvitation
    {
        $issued = DB::transaction(function () use ($actor, $invitation): IssuedUserInvitation {
            $locked = UserInvitation::query()
                ->with(['role', 'clinic', 'clinicAssignments'])
                ->lockForUpdate()
                ->findOrFail($invitation->id);

            $this->assertManageableClinics($actor, $locked->clinicAssignments->pluck('clinic_id')->all());

            if ($locked->isAccepted() || $locked->isRevoked()) {
                throw ValidationException::withMessages([
                    'invitation' => 'La invitación ya no puede reenviarse.',
                ]);
            }

            $keys = $locked->clinicAssignments
                ->mapWithKeys(fn (UserInvitationClinic $assignment): array => [
                    $assignment->clinic_id => $this->pendingKey($locked->email, (int) $assignment->clinic_id),
                ]);

            $hasConflict = UserInvitationClinic::query()
                ->where('user_invitation_id', '!=', $locked->id)
                ->whereIn('pending_key', $keys->values())
                ->lockForUpdate()
                ->exists();

            if ($hasConflict) {
                throw ValidationException::withMessages([
                    'invitation' => 'Ya existe otra invitación pendiente para este correo y clínica.',
                ]);
            }

            foreach ($locked->clinicAssignments as $assignment) {
                $assignment->forceFill([
                    'pending_key' => $keys[(int) $assignment->clinic_id],
                ])->save();
            }

            $rawToken = $this->generateRawToken();
            $locked->forceFill([
                'token_hash' => $this->tokenHash($rawToken),
                'expires_at' => now()->addHours($this->expirationHours()),
            ])->save();

            return new IssuedUserInvitation($locked->fresh(['role', 'clinic', 'clinicAssignments']), $rawToken);
        });

        $this->audit('identity.invitation_resent', $issued->invitation, 'resent');
        $this->notifyAfterCommit($issued);

        return $issued;
    }

    public function revoke(User $actor, UserInvitation $invitation): UserInvitation
    {
        [$revoked, $changed] = DB::transaction(function () use ($actor, $invitation): array {
            $locked = UserInvitation::query()
                ->with(['role', 'clinic', 'clinicAssignments'])
                ->lockForUpdate()
                ->findOrFail($invitation->id);

            $this->assertManageableClinics($actor, $locked->clinicAssignments->pluck('clinic_id')->all());

            if ($locked->isAccepted()) {
                throw ValidationException::withMessages([
                    'invitation' => 'Una invitación aceptada no puede revocarse.',
                ]);
            }

            if ($locked->isRevoked()) {
                return [$locked, false];
            }

            $locked->forceFill(['revoked_at' => now()])->save();
            $locked->clinicAssignments()->update(['pending_key' => null]);

            return [$locked->fresh(['role', 'clinic', 'clinicAssignments']), true];
        });

        if ($changed) {
            $this->audit('identity.invitation_revoked', $revoked, 'revoked');
        }

        return $revoked;
    }

    public function findPendingByToken(string $rawToken): ?UserInvitation
    {
        if ($rawToken === '') {
            return null;
        }

        return UserInvitation::query()
            ->pending()
            ->where('token_hash', $this->tokenHash($rawToken))
            ->with(['role', 'clinic', 'clinicAssignments'])
            ->first();
    }

    private function resolveClinicalRole(string $roleName): Role
    {
        if (! in_array($roleName, ClinicalInvitationRoles::NAMES, true)) {
            throw ValidationException::withMessages([
                'role' => 'Selecciona un rol clínico válido.',
            ]);
        }

        $role = Role::query()
            ->where('name', $roleName)
            ->where('guard_name', 'web')
            ->first();

        if (! $role) {
            throw ValidationException::withMessages([
                'role' => 'El rol clínico seleccionado no está disponible.',
            ]);
        }

        return $role;
    }

    private function assertManageableClinics(User $actor, array $clinicIds): void
    {
        $clinicIds = $this->normalizeClinicIds($clinicIds);
        $manageableIds = ClinicMembership::query()
            ->where('user_id', $actor->id)
            ->whereHas('user', fn ($query) => $query->where('users.status', 'active'))
            ->where('membership_status', 'active')
            ->whereNotNull('role_id')
            ->whereHas('clinic', fn ($query) => $query->where('status', 'active'))
            ->whereHas('role', fn ($query) => $query
                ->where('guard_name', 'web')
                ->whereHas('permissions', fn ($query) => $query
                    ->where('guard_name', 'web')
                    ->where('name', 'users.create')))
            ->whereIn('clinic_id', $clinicIds)
            ->pluck('clinic_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->all();

        if (array_diff($clinicIds, $manageableIds) !== []) {
            throw ValidationException::withMessages([
                'clinic_ids' => 'No puedes invitar usuarios a clínicas que no administras.',
            ]);
        }
    }

    private function doctorMetadata(array $attributes, string $roleName): ?array
    {
        if ($roleName !== 'medico') {
            return null;
        }

        $metadata = array_filter(
            Arr::only($attributes, self::DOCTOR_METADATA_FIELDS),
            fn (mixed $value): bool => $value !== null && $value !== '',
        );

        return $metadata === [] ? null : $metadata;
    }

    private function audit(string $action, UserInvitation $invitation, string $result): void
    {
        AuditLogger::log($action, 'identity', $invitation, [], [
            'invitation_id' => $invitation->id,
            'clinic_id' => $invitation->clinic_id,
            'role' => $invitation->role?->name,
            'existing_user' => $invitation->existing_user_id !== null,
            'expires_at' => $invitation->expires_at->toIso8601String(),
            'result' => $result,
        ], 'Invitación de usuario actualizada.');
    }

    /**
     * Dispatch synchronously only after the outermost database transaction commits.
     * The raw token stays captured in memory and is never serialized to a queue.
     */
    private function notifyAfterCommit(IssuedUserInvitation $issued): void
    {
        DB::afterCommit(function () use ($issued): void {
            Notification::route('mail', $issued->invitation->email)
                ->notify(new UserInvitationNotification($issued->invitation, $issued->rawToken()));
        });
    }

    private function normalizeClinicIds(array $clinicIds): array
    {
        return collect($clinicIds)
            ->map(fn ($clinicId): int => (int) $clinicId)
            ->filter(fn (int $clinicId): bool => $clinicId > 0)
            ->unique()
            ->values()
            ->all();
    }

    private function expirationHours(): int
    {
        return max(1, (int) config('identity.invitations.expiration_hours', 48));
    }

    private function generateRawToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    private function tokenHash(string $rawToken): string
    {
        return hash('sha256', $rawToken);
    }

    private function pendingKey(string $email, int $clinicId): string
    {
        return hash('sha256', $email.'|'.$clinicId);
    }
}
