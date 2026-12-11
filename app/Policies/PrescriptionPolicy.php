<?php

namespace App\Policies;

use App\Models\ClinicMembership;
use App\Models\Prescription;
use App\Models\User;
use App\Services\ClinicAccessResolver;
use Illuminate\Auth\Access\Response;

final class PrescriptionPolicy
{
    public function __construct(
        private readonly ClinicAccessResolver $clinicAccessResolver,
    ) {}

    public function view(User $user, Prescription $prescription): Response
    {
        $context = $this->membershipContext($user, $prescription);

        if ($context instanceof Response) {
            return $context;
        }

        return $this->clinicAccessResolver->allows($user, 'prescriptions.view')
            ? Response::allow()
            : Response::deny('missing_permission');
    }

    public function send(User $user, Prescription $prescription): Response
    {
        $context = $this->membershipContext($user, $prescription);

        if ($context instanceof Response) {
            return $context;
        }

        if (! $this->clinicAccessResolver->allows($user, 'prescriptions.view')
            || ! $this->clinicAccessResolver->allows($user, 'prescriptions.send')) {
            return Response::deny('missing_permission');
        }

        $roleName = $context->role?->name;

        if (! in_array($roleName, ['medico', 'administrador'], true)) {
            return Response::deny('role_not_allowed');
        }

        if ($roleName === 'medico'
            && $denial = $this->ownerDenial($user, $prescription, $context)) {
            return $denial;
        }

        return $this->sendStateDenial($prescription) ?? Response::allow();
    }

    public function sign(User $user, Prescription $prescription): Response
    {
        $context = $this->membershipContext($user, $prescription);

        if ($context instanceof Response) {
            return $context;
        }

        if (! $this->clinicAccessResolver->allows($user, 'prescriptions.sign')) {
            return Response::deny('missing_permission');
        }

        if ($denial = $this->ownerDenial($user, $prescription, $context)) {
            return $denial;
        }

        return $this->mutableDenial($prescription) ?? Response::allow();
    }

    public function update(User $user, Prescription $prescription): Response
    {
        $context = $this->membershipContext($user, $prescription);

        if ($context instanceof Response) {
            return $context;
        }

        if (! $this->clinicAccessResolver->allows($user, 'prescriptions.update')) {
            return Response::deny('missing_permission');
        }

        if ($denial = $this->ownerDenial($user, $prescription, $context)) {
            return $denial;
        }

        return $this->mutableDenial($prescription) ?? Response::allow();
    }

    public function delete(User $user, Prescription $prescription): Response
    {
        $context = $this->membershipContext($user, $prescription);

        if ($context instanceof Response) {
            return $context;
        }

        if (! $this->clinicAccessResolver->allows($user, 'prescriptions.delete')) {
            return Response::deny('missing_permission');
        }

        if ($prescription->hasSignatureArtifacts()) {
            return Response::deny('already_signed');
        }

        return Response::allow();
    }

    private function membershipContext(User $user, Prescription $prescription): ClinicMembership|Response
    {
        $clinicId = (int) ($user->current_clinic_id ?? 0);
        $prescription->loadMissing(['patient', 'doctor']);

        if ($clinicId === 0
            || (int) $prescription->patient?->clinic_id !== $clinicId
            || (int) $prescription->doctor?->clinic_id !== $clinicId) {
            return Response::deny('wrong_clinic');
        }

        if ($user->status !== 'active') {
            return Response::deny('inactive_user');
        }

        $membership = $user->memberships()
            ->with(['clinic', 'role.permissions'])
            ->where('clinic_id', $clinicId)
            ->first();

        if (! $membership
            || $membership->membership_status !== 'active'
            || ! $membership->role_id
            || ! $membership->role) {
            return Response::deny('inactive_membership');
        }

        if ($membership->clinic?->status !== 'active') {
            return Response::deny('inactive_clinic');
        }

        $resolvedMembership = $this->clinicAccessResolver->resolve($user);

        if (! $resolvedMembership
            || (int) $resolvedMembership->id !== (int) $membership->id
            || (int) $resolvedMembership->clinic_id !== $clinicId) {
            return Response::deny('inactive_membership');
        }

        return $resolvedMembership;
    }

    private function ownerDenial(
        User $user,
        Prescription $prescription,
        ClinicMembership $membership,
    ): ?Response {
        if ($membership->role?->name !== 'medico') {
            return Response::deny('not_owner');
        }

        if ($prescription->doctor?->status !== 'active') {
            return Response::deny('inactive_doctor');
        }

        if ((int) $prescription->doctor?->user_id !== (int) $user->id) {
            return Response::deny('not_owner');
        }

        return null;
    }

    private function mutableDenial(Prescription $prescription): ?Response
    {
        if ($prescription->status !== 'active') {
            return Response::deny($prescription->status === 'cancelled' ? 'cancelled' : 'invalid_status');
        }

        if ($prescription->hasSignatureArtifacts()) {
            return Response::deny('already_signed');
        }

        return null;
    }

    private function sendStateDenial(Prescription $prescription): ?Response
    {
        if ($prescription->status !== 'active') {
            return Response::deny($prescription->status === 'cancelled' ? 'cancelled' : 'invalid_status');
        }

        if ($prescription->hasSignatureArtifacts() && ! $prescription->isSigned()) {
            return Response::deny('partial_signature');
        }

        return null;
    }
}
