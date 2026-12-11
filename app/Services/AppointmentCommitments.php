<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\DoctorSchedule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/** Call under the Clinic/configuration write locks, before changing eligibility. */
final class AppointmentCommitments
{
    public function pending(int $clinicId): Builder
    {
        // Unresolved commitments today remain pending until explicitly cancelled/completed.
        return Appointment::where('clinic_id', $clinicId)->whereIn('status', Appointment::BLOCKING_STATUSES)
            ->whereDate('appointment_date', '>=', today(AppointmentBookingService::TIMEZONE)->toDateString());
    }

    public function rejectIfAny(Builder $query, string $field): void
    {
        if ($query->lockForUpdate()->get()->isNotEmpty()) {
            throw ValidationException::withMessages([$field => 'Existen citas pendientes. Cancela o reprograma esas citas antes de cambiar esta configuración; las citas sin sucursal requieren conciliación explícita.']);
        }
    }

    public function protectSchedule(DoctorSchedule $schedule, array $values): void
    {
        if (! $schedule->exists) {
            return;
        }
        $appointments = $this->pending((int) $schedule->clinic_id)->where('doctor_id', $schedule->doctor_id)
            ->where('branch_id', $schedule->branch_id)->lockForUpdate()->get();
        $remaining = DoctorSchedule::where('clinic_id', $schedule->clinic_id)->where('doctor_id', $schedule->doctor_id)
            ->where('branch_id', $schedule->branch_id)->where('status', 'active')->whereKeyNot($schedule->id)->get();
        if (($values['status'] ?? null) === 'active') {
            $remaining->push(new DoctorSchedule($values));
        }
        foreach ($appointments as $appointment) {
            $start = substr($appointment->start_time, 0, 5);
            $end = $appointment->end_time ? substr($appointment->end_time, 0, 5) : null;
            if (! $end || ! $remaining->contains(fn ($block) => (int) $block->weekday === $appointment->appointment_date->dayOfWeekIso
                && substr($block->start_time, 0, 5) <= $start && substr($block->end_time, 0, 5) >= $end)) {
                throw ValidationException::withMessages(['start_time' => 'El cambio dejaría una cita pendiente fuera de su horario de atención.']);
            }
        }
    }
}
