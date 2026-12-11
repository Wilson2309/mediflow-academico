<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Clinic;
use App\Models\ClinicMembership;
use App\Models\Doctor;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class DoctorManagementService
{
    public function __construct(
        private readonly ClinicAccessResolver $clinicAccess,
        private readonly BranchAccessResolver $branchAccess,
    ) {}

    public function clinic(User $actor, string $permission): Clinic
    {
        $membership = $this->clinicAccess->resolve($actor);
        abort_unless($membership && $this->clinicAccess->allows($actor, $permission), 403);

        return $membership->clinic;
    }

    /** Explicit authorization also covers inactive assignments, for historical administration. */
    public function managedBranchIds(User $actor, Clinic $clinic): array
    {
        $membership = $this->clinicAccess->resolve($actor);
        abort_unless($membership && (int) $membership->clinic_id === (int) $clinic->id, 403);

        return DB::table('branch_user')->where('clinic_id', $clinic->id)
            ->where('user_id', $actor->id)->pluck('branch_id')->map(fn ($id) => (int) $id)->all();
    }

    public function visibleDoctors(User $actor, Clinic $clinic): Builder
    {
        $ids = $this->managedBranchIds($actor, $clinic);

        return Doctor::query()->where('clinic_id', $clinic->id)
            ->where(fn ($query) => $query->whereDoesntHave('branches')
                ->orWhereHas('branches', fn ($branches) => $branches->whereIn('branches.id', $ids)));
    }

    public function authorizeDoctor(User $actor, Doctor $doctor, string $permission, bool $write = false): Clinic
    {
        $clinic = $this->clinic($actor, $permission);
        abort_unless((int) $doctor->clinic_id === (int) $clinic->id, 404);
        $ids = $this->managedBranchIds($actor, $clinic);
        $assigned = $doctor->branches()->pluck('branches.id')->map(fn ($id) => (int) $id)->all();
        abort_if($assigned !== [] && array_intersect($assigned, $ids) === [], 403);
        // Shared professional data affects all its branches: deny the entire mutation.
        abort_if($write && array_diff($assigned, $ids) !== [], 403);

        return $clinic;
    }

    public function linkableUsers(Clinic $clinic, ?Doctor $doctor = null): Builder
    {
        return User::query()->where('status', 'active')
            ->whereHas('memberships', fn ($query) => $query
                ->where('clinic_id', $clinic->id)->where('membership_status', 'active')
                ->whereHas('role', fn ($role) => $role->where('guard_name', 'web')->where('name', '!=', 'super_admin')))
            ->whereDoesntHave('roles', fn ($role) => $role->where('name', 'super_admin'))
            ->whereDoesntHave('doctors', fn ($query) => $query->where('clinic_id', $clinic->id)
                ->when($doctor, fn ($query) => $query->where('id', '!=', $doctor->id)));
    }

    public function rules(User $actor, Clinic $clinic, ?Doctor $doctor = null): array
    {
        $activeIds = $this->branchAccess->accessibleBranches($actor, $clinic)->modelKeys();

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'user_id' => ['bail', 'nullable', 'integer', function ($attribute, $value, $fail) use ($clinic, $doctor) {
                if (! $this->linkableUsers($clinic, $doctor)->whereKey($value)->exists()) {
                    $fail('La cuenta no está disponible para este profesional en la clínica activa.');
                }
            }],
            'specialty_id' => ['nullable', 'integer', Rule::exists('specialties', 'id')
                ->where(fn ($query) => $query->where('status', 'active')
                    ->when($doctor?->specialty_id, fn ($query) => $query->orWhere('id', $doctor->specialty_id)))],
            'license_number' => ['nullable', 'string', 'max:255', Rule::unique('doctors', 'license_number')->ignore($doctor?->id)],
            'phone' => ['nullable', 'string', 'max:30'],
            'consultation_fee' => ['required', 'numeric', 'min:0', 'max:999999.99'],
            'status' => ['required', 'in:active,inactive'],
            'branch_ids' => ['sometimes', 'array', 'max:100'],
            'branch_ids.*' => ['bail', 'required', 'integer', 'distinct', Rule::in($activeIds)],
        ];
    }

    /** Call inside the mutation transaction; authorization is checked again under locks. */
    public function lockActorContext(User $actor, string $permission): array
    {
        return app(ClinicOperationContext::class)->resolve($actor, $permission, true);
    }

    public function save(User $actor, array $data, ?Doctor $doctor = null): Doctor
    {
        return DB::transaction(function () use ($actor, $data, $doctor) {
            [$actor, $clinic] = $this->lockActorContext($actor, $doctor ? 'doctors.update' : 'doctors.create');
            if ($doctor) {
                $doctor = Doctor::query()->lockForUpdate()->findOrFail($doctor->id);
                $this->authorizeDoctor($actor, $doctor, 'doctors.update');
            }
            if (! empty($data['user_id'])) {
                User::query()->whereKey($data['user_id'])->lockForUpdate()->get();
                ClinicMembership::query()->where('user_id', $data['user_id'])
                    ->where('clinic_id', $clinic->id)->lockForUpdate()->get();
            }
            $validated = Validator::make($data, $this->rules($actor, $clinic, $doctor))->validate();
            $branchSelectionPresent = array_key_exists('branch_ids', $validated);
            $branchIds = $branchSelectionPresent ? $validated['branch_ids'] : [];
            unset($validated['branch_ids']);
            // Missing optional link on an update preserves it; explicit null unlinks.
            $doctor ??= new Doctor(['clinic_id' => $clinic->id]);
            if ($doctor->exists && $doctor->status === 'active' && $validated['status'] === 'inactive') {
                app(AppointmentCommitments::class)->rejectIfAny(
                    app(AppointmentCommitments::class)->pending($clinic->id)->where('doctor_id', $doctor->id), 'status');
            }
            $doctor->fill($validated)->save();

            if ($branchSelectionPresent) {
                $managedIds = $this->managedBranchIds($actor, $clinic);
                // Preserve inactive history and every assignment outside the actor's scope.
                $currentBranches = $doctor->branches()->lockForUpdate()->get();
                $currentIds = $currentBranches->modelKeys();
                $preservedIds = $currentBranches
                    ->filter(fn (Branch $branch) => $branch->status === 'inactive'
                        || ! in_array((int) $branch->id, $managedIds, true))
                    ->modelKeys();
                $assignments = [];
                foreach (array_unique(array_merge($branchIds, $preservedIds)) as $id) {
                    $assignments[$id] = ['clinic_id' => $clinic->id];
                }
                $desiredIds = array_map('intval', array_keys($assignments));
                $removedIds = collect(array_diff($currentIds, $desiredIds));
                if ($doctor->schedules()->where('status', 'active')->whereIn('branch_id', $removedIds)
                    ->lockForUpdate()->get()->isNotEmpty()) {
                    throw ValidationException::withMessages(['branch_ids' => 'Desactiva los horarios activos de esta sucursal antes de retirar al médico.']);
                }
                $toAttach = array_diff($desiredIds, $currentIds);
                $toDetach = array_diff($currentIds, $desiredIds);
                if ($toDetach !== []) {
                    app(AppointmentCommitments::class)->rejectIfAny(
                        app(AppointmentCommitments::class)->pending($clinic->id)->where('doctor_id', $doctor->id)
                            ->where(fn ($q) => $q->whereIn('branch_id', $toDetach)->orWhereNull('branch_id')), 'branch_ids');
                    $doctor->branches()->detach($toDetach);
                }
                if ($toAttach !== []) {
                    $doctor->branches()->attach(array_fill_keys($toAttach, ['clinic_id' => $clinic->id]));
                }
            }

            return $doctor;
        }, 3);
    }
}
