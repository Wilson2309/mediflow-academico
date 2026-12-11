<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Clinic;
use App\Models\ClinicMembership;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class DoctorScheduleService
{
    public function __construct(private readonly DoctorManagementService $doctors) {}

    public static function rules(array $data = []): array
    {
        return [
            'clinic_id' => ['prohibited'],
            'doctor_id' => ['prohibited'],
            'branch_id' => ['bail', 'required', 'integer', 'min:1'],
            'weekday' => ['bail', 'required', 'integer', 'between:1,7'],
            'start_time' => ['bail', 'required', 'string', 'date_format:H:i'],
            'end_time' => ['bail', 'required', 'string', 'date_format:H:i', function ($attribute, $value, $fail) use ($data) {
                $start = $data['start_time'] ?? null;
                if (is_string($start) && preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $start) && $value <= $start) {
                    $fail('La hora final debe ser posterior al inicio en el mismo día.');
                }
            }],
            'status' => ['bail', 'required', 'string', 'in:active,inactive'],
        ];
    }

    /** Explicit selected Clinic only; reads must never reconcile persisted context. */
    public function authorizeDoctor(User $actor, Doctor $doctor, string $permission): Clinic
    {
        $actor = User::findOrFail($actor->id);
        abort_unless($actor->status === 'active', 403);
        $membership = ClinicMembership::query()->where('user_id', $actor->id)
            ->where('clinic_id', $actor->current_clinic_id ?? $actor->clinic_id)
            ->where('membership_status', 'active')
            ->whereHas('clinic', fn ($q) => $q->where('status', 'active'))
            ->whereHas('role', fn ($q) => $q->where('guard_name', 'web'))
            ->with(['clinic', 'role.permissions'])->first();
        abort_unless($membership && $membership->role->permissions
            ->contains(fn ($p) => $p->name === $permission && $p->guard_name === 'web'), 403);
        abort_unless((int) $doctor->clinic_id === (int) $membership->clinic_id, 404);
        abort_unless($this->hasBranchContext($actor, $doctor, $membership->clinic), 404);

        return $membership->clinic;
    }

    private function branchIds(User $actor, Clinic $clinic): array
    {
        return DB::table('branch_user')->where('user_id', $actor->id)->where('clinic_id', $clinic->id)
            ->pluck('branch_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Historical access is limited to schedules; it never grants Doctor profile access. */
    private function hasBranchContext(User $actor, Doctor $doctor, Clinic $clinic): bool
    {
        $assigned = $doctor->branches()->pluck('branches.id');
        $managed = $this->branchIds($actor, $clinic);

        return $assigned->isEmpty() || $assigned->intersect($managed)->isNotEmpty()
            || $doctor->schedules()->where('clinic_id', $clinic->id)->whereIn('branch_id', $managed)->exists();
    }

    public function branches(User $actor, Doctor $doctor): Collection
    {
        $clinic = $this->authorizeDoctor($actor, $doctor, 'doctors.view');

        return Branch::query()->where('clinic_id', $clinic->id)
            ->whereIn('id', $this->branchIds($actor, $clinic))
            ->where(fn ($q) => $q->whereHas('doctors', fn ($d) => $d->where('doctors.id', $doctor->id))
                ->orWhereIn('id', $doctor->schedules()->where('clinic_id', $clinic->id)->select('branch_id')))
            ->withExists(['doctors as doctor_assigned' => fn ($q) => $q->where('doctors.id', $doctor->id)])
            ->orderBy('name')->get();
    }

    public function listing(User $actor, Doctor $doctor): Collection
    {
        $clinic = $this->authorizeDoctor($actor, $doctor, 'doctors.view');

        return $doctor->schedules()->where('clinic_id', $clinic->id)
            ->whereIn('branch_id', $this->branchIds($actor, $clinic))->orderBy('weekday')->orderBy('start_time')->get();
    }

    public function find(User $actor, Doctor $doctor, int|string $id, string $permission = 'doctors.update'): DoctorSchedule
    {
        $clinic = $this->authorizeDoctor($actor, $doctor, $permission);

        return $doctor->schedules()->where('clinic_id', $clinic->id)
            ->whereIn('branch_id', $this->branchIds($actor, $clinic))->findOrFail($id);
    }

    public function save(User $actor, Doctor $doctor, array $data, int|string|null $id = null): DoctorSchedule
    {
        $this->authorizeDoctor($actor, $doctor, 'doctors.update');

        return DB::transaction(function () use ($actor, $doctor, $data, $id) {
            // Same lock order as Doctor assignment changes; serializes even an empty schedule set.
            [$actor, $clinic] = $this->doctors->lockActorContext($actor, 'doctors.update');
            $doctor = Doctor::query()->lockForUpdate()->findOrFail($doctor->id);
            $this->authorizeDoctor($actor, $doctor, 'doctors.update');
            $schedule = $id === null ? new DoctorSchedule : $this->find($actor, $doctor, $id);
            $values = Validator::make($data, self::rules($data))->validate();
            $branch = $doctor->branches()->where('branches.clinic_id', $clinic->id)
                ->whereIn('branches.id', $this->branchIds($actor, $clinic))->lockForUpdate()->find($values['branch_id']);
            if (! $branch || ($schedule->exists && (int) $schedule->branch_id !== (int) $branch->id)) {
                throw ValidationException::withMessages(['branch_id' => 'Sucursal no disponible para este horario.']);
            }
            if ((! $schedule->exists || $values['status'] === 'active')
                && ($doctor->status !== 'active' || $branch->status !== 'active')) {
                throw ValidationException::withMessages(['status' => 'El médico y la sucursal deben estar activos.']);
            }
            // Store normalized local clock times, never UTC dates or individual slots.
            $values['start_time'] .= ':00';
            $values['end_time'] .= ':00';
            if ($values['status'] === 'active' && $doctor->schedules()->where('clinic_id', $clinic->id)
                ->where('branch_id', $branch->id)->where('weekday', $values['weekday'])->where('status', 'active')
                ->when($schedule->exists, fn ($q) => $q->where('id', '!=', $schedule->id))
                ->where('start_time', '<', $values['end_time'])->where('end_time', '>', $values['start_time'])
                ->lockForUpdate()->get()->isNotEmpty()) {
                throw ValidationException::withMessages(['start_time' => 'El bloque se solapa con otro horario activo.']);
            }
            $old = $schedule->exists ? $this->snapshot($schedule) : [];
            app(AppointmentCommitments::class)->protectSchedule($schedule, $values);
            unset($values['branch_id'], $values['clinic_id'], $values['doctor_id']);
            $schedule->fill($values);
            $schedule->clinic_id = $clinic->id;
            $schedule->doctor_id = $doctor->id;
            $schedule->branch_id = $branch->id;
            $schedule->save();
            $action = $old === [] ? 'created' : (($old['status'] !== $schedule->status)
                ? ($schedule->status === 'active' ? 'activated' : 'deactivated') : 'updated');
            AuditLogger::log('doctor_schedule.'.$action, 'doctors', $schedule, $old, $this->snapshot($schedule));

            return $schedule;
        }, 3);
    }

    /** Returns whether the schedule overview remains visible after deletion. */
    public function delete(User $actor, Doctor $doctor, int|string $id): bool
    {
        $this->authorizeDoctor($actor, $doctor, 'doctors.update');

        return DB::transaction(function () use ($actor, $doctor, $id) {
            [$actor, $clinic] = $this->doctors->lockActorContext($actor, 'doctors.update');
            $doctor = Doctor::query()->lockForUpdate()->findOrFail($doctor->id);
            $schedule = $this->find($actor, $doctor, $id);
            if ($schedule->status !== 'inactive') {
                throw ValidationException::withMessages(['status' => 'Desactiva el bloque antes de eliminarlo.']);
            }
            $old = $this->snapshot($schedule);
            app(AppointmentCommitments::class)->protectSchedule($schedule, ['status' => 'inactive']);
            $schedule->delete();
            AuditLogger::log('doctor_schedule.deleted', 'doctors', $schedule, $old);

            return $this->hasBranchContext($actor, $doctor, $clinic);
        }, 3);
    }

    public function operationalSchedules(User $actor, Clinic $clinic, Doctor $doctor, Branch $branch, int $weekday): Collection
    {
        $context = $this->authorizeDoctor($actor, $doctor, 'doctors.view');
        abort_unless((int) $context->id === (int) $clinic->id && (int) $branch->clinic_id === (int) $clinic->id
            && in_array((int) $branch->id, $this->branchIds($actor, $clinic), true), 404);

        return $this->operationalBlocks($clinic, $doctor, $branch, $weekday);
    }

    /** Internal domain read. The caller must authorize its own operation and Branch first. */
    public function operationalBlocks(Clinic $clinic, Doctor $doctor, Branch $branch, int $weekday): Collection
    {
        abort_unless((int) $doctor->clinic_id === (int) $clinic->id && (int) $branch->clinic_id === (int) $clinic->id, 404);

        return $doctor->schedules()->where('clinic_id', $clinic->id)->where('branch_id', $branch->id)
            ->where('weekday', $weekday)->where('status', 'active')
            ->whereHas('doctor', fn ($q) => $q->where('status', 'active')->where('clinic_id', $clinic->id))
            ->whereHas('branch', fn ($q) => $q->where('status', 'active')->where('clinic_id', $clinic->id)
                ->whereHas('doctors', fn ($d) => $d->where('doctors.id', $doctor->id)))
            ->orderBy('start_time')->get();
    }

    private function snapshot(DoctorSchedule $schedule): array
    {
        return $schedule->only(['clinic_id', 'doctor_id', 'branch_id', 'weekday', 'start_time', 'end_time', 'status']);
    }
}
