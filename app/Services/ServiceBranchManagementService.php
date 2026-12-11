<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Clinic;
use App\Models\ClinicMembership;
use App\Models\Doctor;
use App\Models\Service;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ServiceBranchManagementService
{
    private const SHARED_FIELDS = ['name', 'description', 'price', 'duration_minutes', 'status'];

    public function clinic(User $actor, string $permission): Clinic
    {
        $fresh = User::query()->when(DB::transactionLevel() > 0, fn ($query) => $query->lockForUpdate())->findOrFail($actor->id);
        abort_unless($fresh->status === 'active' && $fresh->current_clinic_id !== null
            && (int) $fresh->current_clinic_id === (int) $actor->current_clinic_id, 403);
        $membership = ClinicMembership::query()->where('user_id', $fresh->id)
            ->where('clinic_id', $fresh->current_clinic_id)->where('membership_status', 'active')
            ->with(['clinic' => fn ($query) => $query->when(DB::transactionLevel() > 0, fn ($query) => $query->lockForUpdate()), 'role.permissions'])
            ->when(DB::transactionLevel() > 0, fn ($query) => $query->lockForUpdate())->first();
        abort_unless($membership?->clinic?->status === 'active'
            && $membership?->role?->guard_name === 'web'
            && $membership->role->permissions->contains(fn ($item) => $item->name === $permission && $item->guard_name === 'web'), 403);

        return $membership->clinic;
    }

    public function authorizeService(User $actor, Service $service, string $permission): Clinic
    {
        $clinic = $this->clinic($actor, $permission);
        abort_unless((int) $service->clinic_id === (int) $clinic->id, 403);

        return $clinic;
    }

    /** Includes inactive granted Branches so configuration can be explicitly removed. */
    private function managedIds(User $actor, Clinic $clinic): array
    {
        return Branch::where('clinic_id', $clinic->id)->whereExists(function ($query) use ($actor, $clinic) {
            $query->selectRaw('1')->from('branch_user')->whereColumn('branch_user.branch_id', 'branches.id')
                ->where('branch_user.clinic_id', $clinic->id)->where('branch_user.user_id', $actor->id);
        })->when(DB::transactionLevel() > 0, fn ($query) => $query->lockForUpdate())->pluck('id')->all();
    }

    public function formContext(User $actor, ?Service $service = null): array
    {
        $clinic = $service ? $this->authorizeService($actor, $service, 'services.update') : $this->clinic($actor, 'services.create');
        $managed = $this->managedIds($actor, $clinic);
        $assigned = $service?->branches()->when(DB::transactionLevel() > 0, fn ($query) => $query->lockForUpdate())->pluck('branches.id')->all() ?? [];
        $linkedDoctors = $service?->doctors()->when(DB::transactionLevel() > 0, fn ($query) => $query->lockForUpdate())->pluck('doctors.id')->all() ?? [];
        $canEditShared = $this->coversSharedScope($clinic, $assigned, $linkedDoctors, $managed);
        $canEditDoctors = $canEditShared;

        return [
            'canEditShared' => $canEditShared,
            'canEditDoctors' => $canEditDoctors,
            'selectedBranchIds' => array_values(array_intersect($assigned, $managed)),
            'branches' => Branch::where('clinic_id', $clinic->id)->whereIn('id', $managed)
                ->where(fn ($query) => $query->where('status', 'active')->orWhereIn('id', $assigned))->orderBy('name')->get(),
            'doctors' => $canEditDoctors ? Doctor::where('clinic_id', $clinic->id)->where('status', 'active')
                ->whereDoesntHave('branches', fn ($query) => $query->whereNotIn('branches.id', $managed))
                ->with('specialty')->orderBy('name')->get() : collect(),
        ];
    }

    public function visibleBranches(User $actor, Service $service): Collection
    {
        $clinic = $this->authorizeService($actor, $service, 'services.view');

        return $service->branches()->where('branches.clinic_id', $clinic->id)
            ->whereIn('branches.id', $this->managedIds($actor, $clinic))->orderBy('name')->get();
    }

    public static function normalizeSelection(array $data): array
    {
        foreach (['branch', 'doctor'] as $relation) {
            // No casting of untrusted arrays, objects or booleans.
            if (in_array($data[$relation.'_selection'] ?? null, ['1', 1], true)
                && ! array_key_exists($relation.'_ids', $data)) {
                $data[$relation.'_ids'] = [];
            }
        }

        return $data;
    }

    public function rules(User $actor, ?Service $service = null): array
    {
        $clinic = $service ? $this->authorizeService($actor, $service, 'services.update') : $this->clinic($actor, 'services.create');
        $presence = $service ? 'sometimes' : 'required';
        $marker = function (string $attribute, mixed $value, $fail) {
            if (! in_array($value, ['1', 1], true)) {
                $fail('La selección debe ser un marcador válido.');
            }
        };

        return [
            'name' => [$presence, 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'price' => [$presence, 'required', 'numeric', 'min:0', 'max:99999999.99'],
            'duration_minutes' => [$presence, 'required', 'integer', 'min:1', 'max:1440'],
            'status' => [$presence, 'required', 'string', Rule::in(['active', 'inactive'])],
            'branch_selection' => ['sometimes', 'required', $marker],
            'doctor_selection' => ['sometimes', 'required', $marker],
            'branch_ids' => ['sometimes', 'array', 'max:100'],
            'branch_ids.*' => ['bail', 'required', 'integer', 'distinct', Rule::in($this->managedIds($actor, $clinic))],
            'doctor_ids' => ['sometimes', 'array'],
            'doctor_ids.*' => ['bail', 'required', 'integer', 'distinct', Rule::exists('doctors', 'id')->where('clinic_id', $clinic->id)],
        ];
    }

    private function coversDoctors(Clinic $clinic, array $doctorIds, array $managed): bool
    {
        return DB::table('doctor_branch')->where('clinic_id', $clinic->id)->whereIn('doctor_id', $doctorIds)
            ->whereNotIn('branch_id', $managed)->when(DB::transactionLevel() > 0, fn ($query) => $query->lockForUpdate())->first() === null;
    }

    private function coversSharedScope(Clinic $clinic, array $assigned, array $doctorIds, array $managed): bool
    {
        return array_diff($assigned, $managed) === [] && $this->coversDoctors($clinic, $doctorIds, $managed);
    }

    private function lockContext(User $actor, string $permission): Clinic
    {
        return app(ClinicOperationContext::class)->resolve($actor, $permission, true)[1];
    }

    public function save(User $actor, array $data, ?Service $service = null): Service
    {
        return DB::transaction(function () use ($actor, $data, $service) {
            $clinic = $this->lockContext($actor, $service ? 'services.update' : 'services.create');
            if ($service) {
                $service = Service::whereKey($service->id)->lockForUpdate()->firstOrFail();
                $this->authorizeService($actor, $service, 'services.update');
            }
            $validated = Validator::make(self::normalizeSelection($data), $this->rules($actor, $service))->validate();
            $managed = $this->managedIds($actor, $clinic);
            $assigned = $service?->branches()->when(DB::transactionLevel() > 0, fn ($query) => $query->lockForUpdate())->pluck('branches.id')->all() ?? [];
            $linkedDoctors = $service?->doctors()->when(DB::transactionLevel() > 0, fn ($query) => $query->lockForUpdate())->pluck('doctors.id')->all() ?? [];
            $model = $service ?? new Service(['clinic_id' => $clinic->id]);
            $model->fill(Arr::only($validated, self::SHARED_FIELDS));
            abort_if($model->isDirty(self::SHARED_FIELDS)
                && ! $this->coversSharedScope($clinic, $assigned, $linkedDoctors, $managed), 403,
                'Los campos compartidos requieren acceso a todas las sucursales del servicio y de sus médicos.');

            if (array_key_exists('doctor_ids', $validated)) {
                $existing = $linkedDoctors;
                $requested = $validated['doctor_ids'];
                if (array_diff($existing, $requested) !== [] || array_diff($requested, $existing) !== []) {
                    $affected = array_unique([...$existing, ...$requested]);
                    Doctor::where('clinic_id', $clinic->id)->whereIn('id', $affected)->orderBy('id')->lockForUpdate()->get();
                    abort_unless(array_diff($assigned, $managed) === [] && $this->coversDoctors($clinic, $affected, $managed), 403);
                }
            }

            if (array_key_exists('branch_ids', $validated)) {
                $newIds = array_diff($validated['branch_ids'], $assigned);
                if (Branch::whereIn('id', $newIds)->where('status', '!=', 'active')->lockForUpdate()->get()->isNotEmpty()) {
                    throw ValidationException::withMessages(['branch_ids' => 'No se puede asignar una sucursal inactiva.']);
                }
            }

            $commitments = app(AppointmentCommitments::class);
            if ($model->exists && $model->isDirty('status') && $model->status === 'inactive') {
                $commitments->rejectIfAny($commitments->pending($clinic->id)->where('service_id', $model->id), 'status');
            }
            if ($model->exists && array_key_exists('doctor_ids', $validated)) {
                $removedDoctors = array_diff($linkedDoctors, $validated['doctor_ids']);
                $commitments->rejectIfAny($commitments->pending($clinic->id)->where('service_id', $model->id)
                    ->whereIn('doctor_id', $removedDoctors), 'doctor_ids');
            }
            $model->save();
            if (array_key_exists('doctor_ids', $validated)) {
                $model->doctors()->sync($validated['doctor_ids']);
            }
            if (array_key_exists('branch_ids', $validated)) {
                $removed = array_diff(array_intersect($assigned, $managed), $validated['branch_ids']);
                if ($removed !== []) {
                    $commitments->rejectIfAny($commitments->pending($clinic->id)->where('service_id', $model->id)
                        ->where(fn ($q) => $q->whereIn('branch_id', $removed)->orWhereNull('branch_id')), 'branch_ids');
                }
                foreach ($removed as $branchId) {
                    $model->branches()->detach($branchId);
                    $this->audit('detached', $model, (int) $branchId);
                }
                foreach (array_diff($validated['branch_ids'], $assigned) as $branchId) {
                    $model->branches()->attach($branchId, ['clinic_id' => $clinic->id]);
                    $this->audit('attached', $model, (int) $branchId);
                }
            }

            return $model;
        }, 3);
    }

    public function delete(User $actor, Service $service): void
    {
        DB::transaction(function () use ($actor, $service) {
            $clinic = $this->lockContext($actor, 'services.delete');
            $service = Service::whereKey($service->id)->lockForUpdate()->firstOrFail();
            $this->authorizeService($actor, $service, 'services.delete');
            $managed = $this->managedIds($actor, $clinic);
            $assigned = $service->branches()->lockForUpdate()->pluck('branches.id')->all();
            $doctors = $service->doctors()->lockForUpdate()->pluck('doctors.id')->all();
            abort_unless(array_diff($assigned, $managed) === [] && $this->coversDoctors($clinic, $doctors, $managed), 403);
            app(AppointmentCommitments::class)->rejectIfAny(
                app(AppointmentCommitments::class)->pending($clinic->id)->where('service_id', $service->id), 'service');
            foreach ($assigned as $branchId) {
                $service->branches()->detach($branchId);
                $this->audit('detached', $service, (int) $branchId);
            }
            $service->delete();
        }, 3);
    }

    public function operationalServices(User $actor, Clinic $clinic, Branch $branch, string $permission = 'services.view'): Collection
    {
        abort_unless(in_array($permission, ['services.view', 'appointments.create|appointments.update'], true), 403);
        $authorized = app(ClinicOperationContext::class)->resolve($actor, $permission)[1];
        abort_unless((int) $authorized->id === (int) $clinic->id, 404);
        $freshBranch = Branch::where('clinic_id', $clinic->id)->whereKey($branch->id)->firstOrFail();
        abort_unless(in_array($freshBranch->id, $this->managedIds($actor, $authorized)), 404);
        if ($freshBranch->status !== 'active') {
            return new Collection;
        }

        return Service::where('clinic_id', $clinic->id)->where('status', 'active')
            ->whereHas('branches', fn ($query) => $query->where('branches.id', $freshBranch->id)
                ->where('branches.clinic_id', $clinic->id)->where('service_branch.clinic_id', $clinic->id))
            ->orderBy('name')->get();
    }

    private function audit(string $action, Service $service, int $branchId): void
    {
        $context = ['clinic_id' => $service->clinic_id, 'service_id' => $service->id, 'branch_id' => $branchId];
        AuditLogger::log('service_branch.'.$action, 'services', $service,
            $action === 'detached' ? $context : [], $action === 'attached' ? $context : []);
    }
}
