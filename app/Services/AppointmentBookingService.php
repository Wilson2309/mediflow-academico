<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Service;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class AppointmentBookingService
{
    public const TIMEZONE = 'America/Guayaquil';

    public function __construct(private readonly ClinicOperationContext $context,
        private readonly DoctorScheduleService $schedules,
        private readonly ServiceBranchManagementService $services) {}

    public static function rules(bool $update = false): array
    {
        $required = $update ? 'sometimes' : 'required';

        return [
            'clinic_id' => ['prohibited'],
            'branch_id' => ['bail', $required, $update ? 'nullable' : 'required', 'integer', 'min:1'],
            'service_id' => ['bail', $required, $update ? 'nullable' : 'required', 'integer', 'min:1'],
            'patient_id' => ['bail', $required, 'required', 'integer', 'min:1'],
            'doctor_id' => ['bail', $required, 'required', 'integer', 'min:1'],
            'appointment_date' => ['bail', $required, 'string', 'date_format:Y-m-d'],
            'start_time' => ['bail', $required, 'string', 'date_format:H:i'],
            // Accepted for old clients, but never used to shorten/extend a Service interval.
            'end_time' => ['bail', 'sometimes', 'nullable', 'string', 'date_format:H:i'],
            'status' => ['bail', $required, 'string', 'in:scheduled,confirmed,completed,cancelled,no_show'],
            'reason' => ['sometimes', 'nullable', 'string'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ];
    }

    public static function availabilityRules(): array
    {
        return [
            'clinic_id' => ['prohibited'],
            'branch_id' => ['bail', 'required', 'integer', 'min:1'],
            'doctor_id' => ['bail', 'required', 'integer', 'min:1'],
            'service_id' => ['bail', 'required', 'integer', 'min:1'],
            'date' => ['bail', 'required', 'string', 'date_format:Y-m-d'],
            'appointment_id' => ['bail', 'nullable', 'integer', 'min:1'],
        ];
    }

    public function clinic(User $actor, string $permission): Clinic
    {
        return $this->context->resolve($actor, $permission)[1];
    }

    public function branches(User $actor, string $permission = 'appointments.create'): Collection
    {
        $clinic = $this->clinic($actor, $permission);

        return Branch::where('clinic_id', $clinic->id)->where('status', 'active')
            ->whereIn('id', $this->branchIds($actor, $clinic))->orderBy('name')->get();
    }

    private function branchIds(User $actor, Clinic $clinic): array
    {
        return DB::table('branch_user')->where('clinic_id', $clinic->id)->where('user_id', $actor->id)
            ->pluck('branch_id')->all();
    }

    public function visible(User $actor, string $permission = 'appointments.view'): Builder
    {
        [$fresh, $clinic, $membership] = $this->context->resolve($actor, $permission);
        $ids = $this->branchIds($fresh, $clinic);
        // Unknown Branch is visible only to an explicitly authorized organization-wide actor.
        $all = $ids !== [] && ! Branch::where('clinic_id', $clinic->id)->whereNotIn('id', $ids)->exists();
        $query = Appointment::where('clinic_id', $clinic->id)->where(function ($q) use ($ids, $all) {
            $q->whereIn('branch_id', $ids);
            if ($all) {
                $q->orWhereNull('branch_id');
            }
        });
        if ($membership->role->name === 'medico') {
            $query->whereIn('doctor_id', Doctor::where('clinic_id', $clinic->id)->where('user_id', $fresh->id)->select('id'));
        }

        return $query;
    }

    public function authorize(User $actor, Appointment $appointment, string $permission = 'appointments.view'): void
    {
        abort_unless($this->visible($actor, $permission)->whereKey($appointment->id)->exists(), 404);
    }

    public function branch(User $actor, Clinic $clinic, int $id, bool $active = true): Branch
    {
        return Branch::where('clinic_id', $clinic->id)->whereIn('id', $this->branchIds($actor, $clinic))
            ->when($active, fn ($q) => $q->where('status', 'active'))->findOrFail($id);
    }

    public function operationalServices(User $actor, int $branchId): Collection
    {
        $clinic = $this->clinic($actor, 'appointments.create|appointments.update');
        $branch = $this->branch($actor, $clinic, $branchId);

        return $this->services->operationalServices($actor, $clinic, $branch, 'appointments.create|appointments.update');
    }

    public function eligibleDoctors(User $actor, int $branchId, int $serviceId): Builder
    {
        $clinic = $this->clinic($actor, 'appointments.create|appointments.update');
        $branch = $this->branch($actor, $clinic, $branchId);
        $service = $this->services->operationalServices($actor, $clinic, $branch, 'appointments.create|appointments.update')->firstWhere('id', $serviceId);
        abort_unless($service, 404);

        return Doctor::where('clinic_id', $clinic->id)->where('status', 'active')
            ->whereHas('branches', fn ($q) => $q->where('branches.id', $branchId)->where('doctor_branch.clinic_id', $clinic->id))
            ->whereHas('services', fn ($q) => $q->where('services.id', $serviceId));
    }

    private function eligibility(User $actor, Clinic $clinic, array $data): array
    {
        $branch = $this->branch($actor, $clinic, (int) $data['branch_id']);
        $doctor = Doctor::where('clinic_id', $clinic->id)->find($data['doctor_id']);
        $service = Service::where('clinic_id', $clinic->id)->find($data['service_id']);
        foreach (['doctor_id' => $doctor, 'service_id' => $service] as $field => $entity) {
            if (! $entity || $entity->status !== 'active') {
                $this->invalid($field, 'El recurso seleccionado no está disponible en esta organización.');
            }
        }
        if (! $doctor->branches()->where('branches.id', $branch->id)->wherePivot('clinic_id', $clinic->id)->exists()) {
            $this->invalid('doctor_id', 'El médico no está disponible en esta sucursal.');
        }
        if (! $service->branches()->where('branches.id', $branch->id)->wherePivot('clinic_id', $clinic->id)->exists()) {
            $this->invalid('service_id', 'El servicio no está disponible en esta sucursal.');
        }
        if (! $doctor->services()->where('services.id', $service->id)->exists()) {
            $this->invalid('doctor_id', 'Este médico no ofrece el servicio seleccionado.');
        }

        return [$branch, $doctor, $service];
    }

    public function availability(User $actor, array $data): array
    {
        $data = Validator::make($data, self::availabilityRules())->validate();
        [$actor, $clinic, $membership] = $this->context->resolve($actor, 'appointments.create|appointments.update');
        [$branch, $doctor, $service] = $this->eligibility($actor, $clinic, $data);
        $ignore = null;
        if (! empty($data['appointment_id'])) {
            abort_unless($membership->role->permissions->contains('name', 'appointments.update'), 404);
            $ignore = $this->visible($actor, 'appointments.update')->findOrFail($data['appointment_id']);
            abort_unless((int) $ignore->doctor_id === (int) $doctor->id, 404);
        }
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $data['date'], self::TIMEZONE);
        $blocks = $this->schedules->operationalBlocks($clinic, $doctor, $branch, $day->dayOfWeekIso);
        $busy = $this->blocking($clinic->id, $doctor->id, $data['date'], $ignore?->id);
        $available = [];
        foreach ($blocks as $block) {
            $end = $this->clock($data['date'], $block->end_time);
            for ($cursor = $this->clock($data['date'], $block->start_time);
                $cursor->addMinutes($service->duration_minutes)->lte($end); $cursor = $cursor->addMinutes(15)) {
                if (! $this->overlaps($busy, $cursor, $cursor->addMinutes($service->duration_minutes))) {
                    $available[] = $cursor->format('H:i');
                }
            }
        }

        return ['available_slots' => array_values(array_unique($available)), 'duration' => (int) $service->duration_minutes,
            'message' => $available === [] ? 'No hay horarios disponibles para la selección.' : null];
    }

    public function save(User $actor, array $input, ?Appointment $target = null): Appointment
    {
        $data = Validator::make($input, self::rules($target !== null))->validate();

        return DB::transaction(function () use ($actor, $data, $target) {
            [$actor, $clinic] = $this->context->resolve($actor, $target ? 'appointments.update' : 'appointments.create', true);
            // Clinic is also the configuration mutex, shared with Doctor/Service/Schedule writers.
            $current = $target ? Appointment::where('clinic_id', $clinic->id)->findOrFail($target->id) : null;
            $values = $current ? array_replace($current->only(['patient_id', 'doctor_id', 'service_id', 'branch_id',
                'status', 'notes', 'reason']), ['appointment_date' => $current->appointment_date->format('Y-m-d'),
                    'start_time' => substr($current->start_time, 0, 5)], $data) : $data;
            Service::where('clinic_id', $clinic->id)->whereIn('id', array_filter([$current?->service_id, $values['service_id'] ?? null]))
                ->orderBy('id')->lockForUpdate()->get();
            Doctor::where('clinic_id', $clinic->id)->whereIn('id', array_filter([$current?->doctor_id, $values['doctor_id']]))
                ->orderBy('id')->lockForUpdate()->get();
            $appointment = $current ? Appointment::whereKey($current->id)->lockForUpdate()->firstOrFail() : new Appointment;
            if ($current) {
                $this->authorize($actor, $appointment, 'appointments.update');
            }
            if (! Patient::where('clinic_id', $clinic->id)->whereKey($values['patient_id'])->exists()) {
                $this->invalid('patient_id', 'El paciente no está disponible en esta organización.');
            }
            $changed = ! $current || $this->contextChanged($appointment, $values);
            $reactivating = $current && ! in_array($current->status, Appointment::BLOCKING_STATUSES, true)
                && in_array($values['status'], Appointment::BLOCKING_STATUSES, true);
            if ($current && $changed && ! in_array($current->status, Appointment::BLOCKING_STATUSES, true) && ! $reactivating) {
                $this->invalid('appointment', 'Una cita finalizada requiere una reactivación explícita para reprogramarse.');
            }
            if ($current && $changed) {
                $this->protectHistory($appointment);
            }
            if ($changed || $reactivating) {
                if (empty($values['branch_id']) || empty($values['service_id'])) {
                    $this->invalid(empty($values['branch_id']) ? 'branch_id' : 'service_id', 'La reprogramación requiere sucursal y servicio explícitos.');
                }
                [$branch, $doctor, $service] = $this->eligibility($actor, $clinic, $values);
                $start = $this->clock($values['appointment_date'], $values['start_time']);
                $end = $start->addMinutes($service->duration_minutes);
                if ($current && (! $current->end_time
                    || ! $this->clock($values['appointment_date'], $current->end_time)->eq($end)
                    || ! $this->clock($values['appointment_date'], $current->start_time)->eq($start))) {
                    $this->protectHistory($appointment);
                }
                $blocks = $this->schedules->operationalBlocks($clinic, $doctor, $branch, $start->dayOfWeekIso);
                if ($end->toDateString() !== $start->toDateString() || ! $blocks->contains(function ($block) use ($start, $end, $values) {
                    $blockStart = $this->clock($values['appointment_date'], $block->start_time);

                    return $start->gte($blockStart) && $end->lte($this->clock($values['appointment_date'], $block->end_time))
                        && ((int) $blockStart->diffInMinutes($start)) % 15 === 0;
                })) {
                    $this->invalid('start_time', 'El intervalo no cabe en un horario de atención disponible.');
                }
                if ($this->overlaps($this->blocking($clinic->id, $doctor->id, $values['appointment_date'], $current?->id, true), $start, $end)) {
                    $this->invalid('start_time', 'Horario no disponible.');
                }
                $values['end_time'] = $end->format('H:i');
            } else {
                // Administrative changes never rewrite a stored historical interval.
                $values['start_time'] = $appointment->start_time;
                $values['end_time'] = $appointment->end_time;
            }
            $old = $current ? $this->snapshot($appointment) : [];
            $appointment->fill(collect($values)->except(['branch_id', 'clinic_id'])->all());
            $appointment->clinic_id = $clinic->id;
            $appointment->branch_id = $values['branch_id'] ?? null;
            $appointment->save();
            $this->syncPendingPayment($appointment);
            $action = ! $current ? 'created' : (($old['branch_id'] ?? null) != $appointment->branch_id ? 'branch_changed'
                : ($changed ? 'rescheduled' : ($old['status'] !== $appointment->status ? $appointment->status : 'updated')));
            $this->audit($actor, 'appointment.'.$action, $appointment, $old, $this->snapshot($appointment));

            return $appointment;
        }, 3);
    }

    private function contextChanged(Appointment $appointment, array $values): bool
    {
        foreach (['patient_id', 'doctor_id', 'service_id', 'branch_id'] as $field) {
            if (($appointment->$field === null ? null : (int) $appointment->$field) !==
                (isset($values[$field]) ? (int) $values[$field] : null)) {
                return true;
            }
        }

        return $appointment->appointment_date->format('Y-m-d') !== $values['appointment_date']
            || substr($appointment->start_time, 0, 5) !== $values['start_time'];
    }

    private function protectHistory(Appointment $appointment): void
    {
        if ($appointment->consultation()->exists() || Payment::where('appointment_id', $appointment->id)
            ->whereIn('payment_status', ['paid', 'refunded'])->exists()) {
            $this->invalid('appointment', 'La cita conserva historia clínica o un pago liquidado; no puede cambiar su identidad, sucursal ni horario.');
        }
    }

    public function delete(User $actor, Appointment $target): void
    {
        DB::transaction(function () use ($actor, $target) {
            [$actor] = $this->context->resolve($actor, 'appointments.delete', true);
            $appointment = Appointment::whereKey($target->id)->lockForUpdate()->firstOrFail();
            $this->authorize($actor, $appointment, 'appointments.delete');
            $this->protectHistory($appointment);
            $this->audit($actor, 'appointment.deleted', $appointment, $this->snapshot($appointment), []);
            $appointment->delete();
        }, 3);
    }

    private function blocking(int $clinicId, int $doctorId, string $date, ?int $ignore = null, bool $lock = false): Collection
    {
        // Intentionally no Branch condition: unknown and foreign-Branch commitments still block.
        return Appointment::where('clinic_id', $clinicId)->where('doctor_id', $doctorId)->whereDate('appointment_date', $date)
            ->whereIn('status', Appointment::BLOCKING_STATUSES)->when($ignore, fn ($q) => $q->whereKeyNot($ignore))
            ->with('service')->when($lock, fn ($q) => $q->lockForUpdate())->get();
    }

    private function overlaps(Collection $busy, CarbonImmutable $start, CarbonImmutable $end): bool
    {
        return $busy->contains(function ($row) use ($start, $end) {
            $from = $this->clock($row->appointment_date->format('Y-m-d'), $row->start_time);
            $to = $row->end_time ? $this->clock($row->appointment_date->format('Y-m-d'), $row->end_time)
                : $from->addMinutes($row->service?->duration_minutes ?: 30);

            return $from->lt($end) && $to->gt($start);
        });
    }

    private function clock(string $date, string $time): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $date.' '.(strlen($time) === 5 ? $time.':00' : $time), self::TIMEZONE);
    }

    private function snapshot(Appointment $appointment): array
    {
        return ['appointment_id' => $appointment->id, ...$appointment->only(['clinic_id', 'branch_id', 'doctor_id', 'service_id',
            'appointment_date', 'start_time', 'end_time', 'status'])];
    }

    private function audit(User $actor, string $action, Appointment $appointment, array $old, array $new): void
    {
        $log = AuditLogger::log($action, 'appointments', $appointment, $old, $new);
        if (! $log?->exists) {
            $this->invalid('appointment', 'No se pudo registrar la operación; vuelve a intentarlo.');
        }
        // Domain callers also supply the actor explicitly (jobs and concurrency proofs).
        if ((int) $log->user_id !== (int) $actor->id) {
            $log->update(['user_id' => $actor->id]);
        }
    }

    /** Existing Payment/Consultation transitions run under the same Clinic transaction. */
    public function auditStatusTransition(User $actor, Appointment $appointment, string $previousStatus): void
    {
        $new = $this->snapshot($appointment);
        $this->audit($actor, 'appointment.'.$appointment->status, $appointment,
            array_replace($new, ['status' => $previousStatus]), $new);
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private function syncPendingPayment(Appointment $appointment): void
    {
        $appointment->loadMissing(['doctor', 'service', 'payment']);
        $payment = $appointment->payment;

        if ($appointment->status === 'cancelled') {
            if ($payment && $payment->payment_status === 'pending') {
                $old = AuditLogger::modelSnapshot($payment);
                $payment->update([
                    'payment_status' => 'cancelled',
                    'notes' => 'Pago cancelado automaticamente porque la cita fue cancelada.',
                ]);
                AuditLogger::log('payment.cancelled', 'payments', $payment, $old, AuditLogger::modelSnapshot($payment), 'Pago pendiente cancelado automaticamente desde cita medica.');
            }

            return;
        }

        if ($payment && $payment->payment_status !== 'pending') {
            return;
        }

        $paymentData = $this->pendingPaymentData($appointment);

        $old = $payment ? AuditLogger::modelSnapshot($payment) : [];
        $syncedPayment = Payment::updateOrCreate(
            ['appointment_id' => $appointment->id],
            $paymentData,
        );

        $appointment->setRelation('payment', $syncedPayment);

        AuditLogger::log($syncedPayment->wasRecentlyCreated ? 'payment.pending_created' : 'payment.updated', 'payments', $syncedPayment, $old, AuditLogger::modelSnapshot($syncedPayment), $syncedPayment->wasRecentlyCreated ? 'Pago pendiente generado automaticamente desde cita medica.' : 'Pago pendiente actualizado automaticamente desde cita medica.');
    }

    private function pendingPaymentData(Appointment $appointment): array
    {
        $amount = (float) ($appointment->service?->price ?? 0);
        $notes = 'Pago generado automaticamente desde cita medica.';

        if ($amount <= 0) {
            $amount = (float) ($appointment->doctor?->consultation_fee ?? 0);
        }

        if ($amount <= 0) {
            $amount = 0;
            $notes .= ' Monto pendiente por definir.';
        }

        return [
            'clinic_id' => $appointment->clinic_id,
            'patient_id' => $appointment->patient_id,
            'appointment_id' => $appointment->id,
            'service_id' => $appointment->service_id,
            'amount' => $amount,
            'payment_method' => 'cash',
            'payment_status' => 'pending',
            'payment_date' => null,
            'notes' => $notes,
        ];
    }
}
