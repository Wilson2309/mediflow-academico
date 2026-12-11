<?php

namespace App\Services\Reports;

use App\Models\Appointment;
use App\Models\Consultation;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Service;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class ClinicMetricsService
{
    public function appointmentsQuery(int $clinicId, Carbon $start, Carbon $end): Builder
    {
        return Appointment::query()
            ->where('clinic_id', $clinicId)
            ->where('appointment_date', '>=', $start->toDateString())
            ->where('appointment_date', '<', $end->copy()->addDay()->toDateString());
    }

    public function consultationsQuery(int $clinicId, Carbon $start, Carbon $end): Builder
    {
        return Consultation::query()
            ->whereHas('patient', fn (Builder $query) => $query->where('clinic_id', $clinicId))
            ->whereBetween('consultation_date', [$start, $end]);
    }

    public function paymentPeriod(
        Builder $query,
        Carbon $start,
        Carbon $end,
        string $paymentDate = 'payment_date',
        string $createdAt = 'created_at',
    ): Builder {
        return $query->where(function (Builder $query) use ($start, $end, $paymentDate, $createdAt): void {
            $query->whereBetween($paymentDate, [$start, $end])
                ->orWhere(function (Builder $query) use ($start, $end, $paymentDate, $createdAt): void {
                    $query->whereNull($paymentDate)->whereBetween($createdAt, [$start, $end]);
                });
        });
    }

    /** @return Collection<string, int> */
    public function appointmentStatusCounts(Builder $query): Collection
    {
        return (clone $query)
            ->reorder()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total) => (int) $total);
    }

    /** @return array<string, int|float> */
    public function appointmentSummary(Builder $query): array
    {
        $total = (clone $query)->count();
        $statuses = $this->appointmentStatusCounts($query);
        $cancelled = (int) ($statuses['cancelled'] ?? 0);
        $noShow = (int) ($statuses['no_show'] ?? 0);

        return [
            'total' => $total,
            'scheduled' => (int) ($statuses['scheduled'] ?? 0),
            'confirmed' => (int) ($statuses['confirmed'] ?? 0),
            'completed' => (int) ($statuses['completed'] ?? 0),
            'cancelled' => $cancelled,
            'noShow' => $noShow,
            'cancellationRate' => $total > 0 ? round(($cancelled / $total) * 100, 1) : 0,
            'noShowRate' => $total > 0 ? round(($noShow / $total) * 100, 1) : 0,
        ];
    }

    public function appointmentsByDate(Builder $query): Collection
    {
        return (clone $query)
            ->reorder()
            ->selectRaw('appointment_date as bucket, COUNT(*) as total')
            ->groupBy('appointment_date')
            ->orderBy('appointment_date')
            ->get();
    }

    public function appointmentsByDoctor(Builder $query, int $limit = 10): Collection
    {
        return (clone $query)
            ->reorder()
            ->with('doctor.user:id,name')
            ->selectRaw('doctor_id, COUNT(*) as total')
            ->groupBy('doctor_id')
            ->orderByDesc('total')
            ->limit($limit)
            ->get();
    }

    public function appointmentsByService(Builder $query, int $limit = 10): Collection
    {
        return (clone $query)
            ->reorder()
            ->whereNotNull('service_id')
            ->with('service:id,name')
            ->selectRaw('service_id, COUNT(*) as total')
            ->groupBy('service_id')
            ->orderByDesc('total')
            ->limit($limit)
            ->get();
    }

    public function consultationsByDate(Builder $query): Collection
    {
        return (clone $query)
            ->reorder()
            ->selectRaw('DATE(consultation_date) as bucket, COUNT(*) as total')
            ->groupByRaw('DATE(consultation_date)')
            ->orderBy('bucket')
            ->get();
    }

    public function consultationsByDoctor(Builder $query, int $limit = 10): Collection
    {
        return (clone $query)
            ->reorder()
            ->with('doctor.user:id,name')
            ->selectRaw('doctor_id, COUNT(*) as total')
            ->groupBy('doctor_id')
            ->orderByDesc('total')
            ->limit($limit)
            ->get();
    }

    public function newPatientsCount(int $clinicId, Carbon $start, Carbon $end): int
    {
        return Patient::query()
            ->where('clinic_id', $clinicId)
            ->whereBetween('created_at', [$start, $end])
            ->count();
    }

    public function activePatientsCount(int $clinicId): int
    {
        return Patient::query()
            ->where('clinic_id', $clinicId)
            ->where('status', 'active')
            ->count();
    }

    public function newPatientsByDate(int $clinicId, Carbon $start, Carbon $end): Collection
    {
        return Patient::query()
            ->where('clinic_id', $clinicId)
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw('DATE(created_at) as bucket, COUNT(*) as total')
            ->groupByRaw('DATE(created_at)')
            ->orderBy('bucket')
            ->get();
    }

    public function activeDoctorsCount(int $clinicId): int
    {
        return Doctor::query()
            ->where('clinic_id', $clinicId)
            ->where('status', 'active')
            ->count();
    }

    public function activeServicesCount(int $clinicId): int
    {
        return Service::query()
            ->where('clinic_id', $clinicId)
            ->where('status', 'active')
            ->count();
    }

    /** @return array<string, int|float> */
    public function paymentSummary(Builder $query): array
    {
        $paid = (clone $query)->where('payment_status', 'paid');
        $pending = (clone $query)->where('payment_status', 'pending');
        $cancelled = (clone $query)->where('payment_status', 'cancelled');
        $refunded = (clone $query)->where('payment_status', 'refunded');

        return [
            'totalAmount' => (float) (clone $query)->sum('amount'),
            'paidIncome' => (float) (clone $paid)->sum('amount'),
            'pendingAmount' => (float) (clone $pending)->sum('amount'),
            'cancelledAmount' => (float) (clone $cancelled)->sum('amount'),
            'refundedAmount' => (float) (clone $refunded)->sum('amount'),
            'totalPayments' => (clone $query)->count(),
            'paidPayments' => (clone $paid)->count(),
            'pending' => (clone $pending)->count(),
            'cancelled' => (clone $cancelled)->count(),
            'refunded' => (clone $refunded)->count(),
            'averagePayment' => (float) ((clone $paid)->avg('amount') ?? 0),
            'patientsWithPendingPayments' => (clone $pending)->distinct('patient_id')->count('patient_id'),
        ];
    }

    public function paymentMethodTotals(Builder $query): Collection
    {
        return (clone $query)
            ->reorder()
            ->selectRaw('payment_method, COUNT(*) as total_count, SUM(amount) as total_amount')
            ->groupBy('payment_method')
            ->get()
            ->keyBy('payment_method');
    }

    public function paidIncomeByService(Builder $query, int $limit = 10): Collection
    {
        return (clone $query)
            ->reorder()
            ->where('payment_status', 'paid')
            ->whereNotNull('service_id')
            ->with('service:id,name')
            ->selectRaw('service_id, SUM(amount) as total')
            ->groupBy('service_id')
            ->orderByDesc('total')
            ->limit($limit)
            ->get();
    }

    public function paidIncomeByDate(Builder $query): Collection
    {
        return (clone $query)
            ->reorder()
            ->where('payment_status', 'paid')
            ->selectRaw('DATE(COALESCE(payment_date, created_at)) as bucket, SUM(amount) as total')
            ->groupByRaw('DATE(COALESCE(payment_date, created_at))')
            ->orderBy('bucket')
            ->get();
    }

    public function paymentStatusCounts(Builder $query): Collection
    {
        return (clone $query)
            ->reorder()
            ->selectRaw('payment_status, COUNT(*) as total_count, SUM(amount) as total_amount')
            ->groupBy('payment_status')
            ->get()
            ->keyBy('payment_status');
    }

    public function servicesUsage(Builder $appointmentsQuery, int $limit = 10): Collection
    {
        return $this->appointmentsByService($appointmentsQuery, $limit);
    }

    public function distinctServicesUsed(Builder $appointmentsQuery): int
    {
        return (clone $appointmentsQuery)
            ->distinct('service_id')
            ->count('service_id');
    }

    public function paymentsQuery(int $clinicId, Carbon $start, Carbon $end): Builder
    {
        return $this->paymentPeriod(
            Payment::query()->where('clinic_id', $clinicId),
            $start,
            $end,
        );
    }
}
