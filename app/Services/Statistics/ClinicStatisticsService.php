<?php

namespace App\Services\Statistics;

use App\Services\BranchReadScope;
use App\Services\Reports\ClinicMetricsService;
use App\Support\Statistics\StatisticsIndicatorCatalog;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use InvalidArgumentException;

final class ClinicStatisticsService
{
    public function __construct(
        private readonly ClinicMetricsService $metrics,
    ) {}

    /** @param array<string, mixed> $period */
    public function build(BranchReadScope $scope, string $indicator, array $period, string $chartType): array
    {
        $clinicId = $scope->clinicId;
        $metadata = StatisticsIndicatorCatalog::find($indicator);

        if (! $metadata || ! in_array($chartType, $metadata['allowed_chart_types'], true)) {
            throw new InvalidArgumentException('Unsupported statistics indicator or chart type.');
        }

        $start = $period['start'];
        $end = $period['end'];
        $previousStart = $period['comparison']['start'];
        $previousEnd = $period['comparison']['end'];

        $result = match ($indicator) {
            'consultations' => $this->consultations($scope, $start, $end, $previousStart, $previousEnd),
            'appointments' => $this->appointments($scope, $start, $end, $previousStart, $previousEnd, $chartType),
            'patients' => $this->patients($clinicId, $start, $end, $previousStart, $previousEnd),
            'doctors' => $this->doctors($scope, $start, $end, $previousStart, $previousEnd),
            'services' => $this->services($scope, $start, $end, $previousStart, $previousEnd),
            'income' => $this->income($scope, $start, $end, $previousStart, $previousEnd),
            'payments' => $this->payments($scope, $start, $end, $previousStart, $previousEnd),
            default => throw new InvalidArgumentException('Unsupported statistics indicator.'),
        };

        return [
            'scope_label' => $indicator === 'patients' ? 'Catálogo de pacientes de la clínica' : $scope->label(),
            'indicator' => $indicator,
            'label' => $metadata['label'],
            'description' => $metadata['description'],
            'chart_type' => $chartType,
            'period' => [
                'key' => $period['key'],
                'start' => $start->toDateString(),
                'end' => $end->toDateString(),
                'label' => $period['label'],
                'timezone' => $period['timezone'],
            ],
            'comparison_period' => [
                'start' => $previousStart->toDateString(),
                'end' => $previousEnd->toDateString(),
                'label' => $period['comparison']['label'],
            ],
            'summary' => $this->comparison(
                $result['current'],
                $result['previous'],
                $metadata['polarity'],
            ),
            'series' => $result['empty'] ? [] : $result['series'],
            'insights' => $result['empty'] ? [] : $result['insights'],
            'empty' => $result['empty'],
            'empty_message' => $result['empty'] ? 'No hay datos registrados para este periodo.' : null,
        ];
    }

    /** @return array<string, int|float|string|null> */
    public function comparison(int|float $current, int|float $previous, string $polarity): array
    {
        $absoluteChange = $current - $previous;

        if ($current == $previous) {
            return [
                'current' => $current,
                'previous' => $previous,
                'absolute_change' => $absoluteChange,
                'percentage_change' => 0.0,
                'trend' => 'flat',
                'polarity' => $polarity,
                'label' => 'Sin variación',
            ];
        }

        if ($previous == 0) {
            return [
                'current' => $current,
                'previous' => $previous,
                'absolute_change' => $absoluteChange,
                'percentage_change' => null,
                'trend' => 'up',
                'polarity' => $polarity,
                'label' => 'Nuevo respecto al periodo anterior',
            ];
        }

        $percentage = round(($absoluteChange / $previous) * 100, 1);

        return [
            'current' => $current,
            'previous' => $previous,
            'absolute_change' => $absoluteChange,
            'percentage_change' => $percentage,
            'trend' => $absoluteChange > 0 ? 'up' : 'down',
            'polarity' => $polarity,
            'label' => $this->percentageLabel($percentage),
        ];
    }

    private function consultations(BranchReadScope $scope, Carbon $start, Carbon $end, Carbon $previousStart, Carbon $previousEnd): array
    {
        $currentQuery = $scope->consultations($this->metrics->consultationsQuery($scope->clinicId, $start, $end));
        $previousQuery = $scope->consultations($this->metrics->consultationsQuery($scope->clinicId, $previousStart, $previousEnd));
        $current = (clone $currentQuery)->count();
        $daily = $this->metrics->consultationsByDate($currentQuery);

        return [
            'current' => $current,
            'previous' => (clone $previousQuery)->count(),
            'series' => $this->temporalSeries($daily, $start, $end),
            'insights' => [
                $this->insight('total', 'Total', $current),
                $this->insight('daily_average', 'Promedio diario', $this->average($current, $start, $end)),
                $this->insight('peak_day', 'Día con mayor actividad', $this->peakLabel($daily)),
                $this->insight('peak_value', 'Máximo diario', $this->peakValue($daily)),
            ],
            'empty' => $current === 0,
        ];
    }

    private function appointments(BranchReadScope $scope, Carbon $start, Carbon $end, Carbon $previousStart, Carbon $previousEnd, string $chartType): array
    {
        $currentQuery = $scope->appointments($this->metrics->appointmentsQuery($scope->clinicId, $start, $end));
        $previousQuery = $scope->appointments($this->metrics->appointmentsQuery($scope->clinicId, $previousStart, $previousEnd));
        $summary = $this->metrics->appointmentSummary($currentQuery);
        $previous = $this->metrics->appointmentSummary($previousQuery);
        $statuses = $this->metrics->appointmentStatusCounts($currentQuery);
        $series = $chartType === 'doughnut'
            ? $this->statusSeries($statuses, $this->appointmentStatusLabels())
            : $this->temporalSeries($this->metrics->appointmentsByDate($currentQuery), $start, $end);

        return [
            'current' => $summary['total'],
            'previous' => $previous['total'],
            'series' => $series,
            'insights' => [
                $this->insight('total', 'Total', $summary['total']),
                $this->insight('completed', 'Completadas', $summary['completed']),
                $this->insight('cancellation_rate', 'Tasa de cancelación', $summary['cancellationRate'], 'higher_is_worse'),
                $this->insight('no_show', 'No asistió', $summary['noShow'], 'higher_is_worse'),
            ],
            'empty' => $summary['total'] === 0,
        ];
    }

    private function patients(int $clinicId, Carbon $start, Carbon $end, Carbon $previousStart, Carbon $previousEnd): array
    {
        $current = $this->metrics->newPatientsCount($clinicId, $start, $end);
        $daily = $this->metrics->newPatientsByDate($clinicId, $start, $end);

        return [
            'current' => $current,
            'previous' => $this->metrics->newPatientsCount($clinicId, $previousStart, $previousEnd),
            'series' => $this->temporalSeries($daily, $start, $end),
            'insights' => [
                $this->insight('new', 'Pacientes nuevos', $current),
                $this->insight('active_total', 'Pacientes activos', $this->metrics->activePatientsCount($clinicId)),
                $this->insight('daily_average', 'Promedio diario', $this->average($current, $start, $end)),
                $this->insight('peak_day', 'Día con más registros', $this->peakLabel($daily)),
            ],
            'empty' => $current === 0,
        ];
    }

    private function doctors(BranchReadScope $scope, Carbon $start, Carbon $end, Carbon $previousStart, Carbon $previousEnd): array
    {
        $currentQuery = $scope->consultations($this->metrics->consultationsQuery($scope->clinicId, $start, $end));
        $previousQuery = $scope->consultations($this->metrics->consultationsQuery($scope->clinicId, $previousStart, $previousEnd));
        $current = (clone $currentQuery)->count();
        $rows = $this->metrics->consultationsByDoctor($currentQuery);
        $activeDoctors = $this->metrics->activeDoctorsCount($scope->clinicId);
        $top = $rows->first();

        return [
            'current' => $current,
            'previous' => (clone $previousQuery)->count(),
            'series' => $rows->map(fn ($row) => [
                'label' => $row->doctor?->name ?? 'Médico sin nombre',
                'value' => (int) $row->total,
            ])->values()->all(),
            'insights' => [
                $this->insight('top_doctor', 'Mayor actividad', $top?->doctor?->name),
                $this->insight('total_consultations', 'Consultas', $current),
                $this->insight('average_per_active_doctor', 'Promedio por médico activo de la clínica', $activeDoctors > 0 ? round($current / $activeDoctors, 1) : 0),
            ],
            'empty' => $current === 0,
        ];
    }

    private function services(BranchReadScope $scope, Carbon $start, Carbon $end, Carbon $previousStart, Carbon $previousEnd): array
    {
        $currentQuery = $scope->appointments($this->metrics->appointmentsQuery($scope->clinicId, $start, $end))->whereNotNull('service_id');
        $previousQuery = $scope->appointments($this->metrics->appointmentsQuery($scope->clinicId, $previousStart, $previousEnd))->whereNotNull('service_id');
        $current = (clone $currentQuery)->count();
        $rows = $this->metrics->servicesUsage($currentQuery);
        $top = $rows->first();
        $servicesUsed = $this->metrics->distinctServicesUsed($currentQuery);

        return [
            'current' => $current,
            'previous' => (clone $previousQuery)->count(),
            'series' => $rows->map(fn ($row) => [
                'label' => $row->service?->name ?? 'Servicio sin nombre',
                'value' => (int) $row->total,
            ])->values()->all(),
            'insights' => [
                $this->insight('top_service', 'Servicio principal', $top?->service?->name),
                $this->insight('appointments_with_service', 'Citas con servicio', $current),
                $this->insight('services_used', 'Servicios utilizados', $servicesUsed),
                $this->insight('top_share', 'Participación principal', $current > 0 ? round(((int) ($top?->total ?? 0) / $current) * 100, 1) : 0),
            ],
            'empty' => $current === 0,
        ];
    }

    private function income(BranchReadScope $scope, Carbon $start, Carbon $end, Carbon $previousStart, Carbon $previousEnd): array
    {
        $currentQuery = $scope->payments($this->metrics->paymentsQuery($scope->clinicId, $start, $end));
        $previousQuery = $scope->payments($this->metrics->paymentsQuery($scope->clinicId, $previousStart, $previousEnd));
        $summary = $this->metrics->paymentSummary($currentQuery);
        $previous = $this->metrics->paymentSummary($previousQuery);
        $daily = $this->metrics->paidIncomeByDate($currentQuery);
        $paidMethods = $this->metrics->paymentMethodTotals((clone $currentQuery)->where('payment_status', 'paid'));
        $topMethod = $paidMethods->sortByDesc('total_count')->keys()->first();

        return [
            'current' => $summary['paidIncome'],
            'previous' => $previous['paidIncome'],
            'series' => $this->temporalSeries($daily, $start, $end),
            'insights' => [
                $this->insight('paid_income', 'Ingresos pagados', $summary['paidIncome'], 'higher_is_better'),
                $this->insight('daily_average', 'Promedio diario', $this->average($summary['paidIncome'], $start, $end), 'higher_is_better'),
                $this->insight('best_day', 'Mejor día', $this->peakLabel($daily), 'higher_is_better'),
                $this->insight('top_payment_method', 'Método más usado', $this->paymentMethodLabels()[$topMethod] ?? null),
            ],
            'empty' => $summary['paidIncome'] == 0,
        ];
    }

    private function payments(BranchReadScope $scope, Carbon $start, Carbon $end, Carbon $previousStart, Carbon $previousEnd): array
    {
        $currentQuery = $scope->payments($this->metrics->paymentsQuery($scope->clinicId, $start, $end));
        $previousQuery = $scope->payments($this->metrics->paymentsQuery($scope->clinicId, $previousStart, $previousEnd));
        $summary = $this->metrics->paymentSummary($currentQuery);
        $previous = $this->metrics->paymentSummary($previousQuery);
        $statuses = $this->metrics->paymentStatusCounts($currentQuery);
        $methods = $this->metrics->paymentMethodTotals($currentQuery);
        $topMethod = $methods->sortByDesc('total_count')->keys()->first();

        return [
            'current' => $summary['totalPayments'],
            'previous' => $previous['totalPayments'],
            'series' => $this->statusSeries($statuses, $this->paymentStatusLabels()),
            'insights' => [
                $this->insight('paid_count', 'Pagados', $summary['paidPayments'], 'higher_is_better'),
                $this->insight('pending_count', 'Pendientes del periodo', $summary['pending'], 'higher_is_worse'),
                $this->insight('pending_amount', 'Monto pendiente del periodo', $summary['pendingAmount'], 'higher_is_worse'),
                $this->insight('top_payment_method', 'Método más usado', $this->paymentMethodLabels()[$topMethod] ?? null),
            ],
            'empty' => $summary['totalPayments'] === 0,
        ];
    }

    private function temporalSeries(Collection $rows, Carbon $start, Carbon $end): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        $days = (int) $start->diffInDays($end) + 1;
        $granularity = $days <= 31 ? 'daily' : ($days <= 180 ? 'weekly' : 'monthly');
        $values = [];

        foreach ($rows as $row) {
            $date = Carbon::parse((string) $row->bucket, $start->getTimezone())->startOfDay();
            $key = $this->bucketKey($date, $start, $granularity);
            $values[$key] = ($values[$key] ?? 0) + (float) $row->total;
        }

        $series = [];
        $cursor = $start->copy()->startOfDay();

        while ($cursor->lte($end)) {
            $key = $this->bucketKey($cursor, $start, $granularity);
            $series[$key] = [
                'label' => $key,
                'value' => $this->numericValue($values[$key] ?? 0),
            ];

            $cursor = match ($granularity) {
                'daily' => $cursor->addDay(),
                'weekly' => $cursor->addDays(7),
                default => $cursor->addMonthNoOverflow()->startOfMonth(),
            };
        }

        return array_values($series);
    }

    private function bucketKey(Carbon $date, Carbon $start, string $granularity): string
    {
        return match ($granularity) {
            'daily' => $date->toDateString(),
            'weekly' => $start->copy()->addDays(intdiv((int) $start->diffInDays($date), 7) * 7)->toDateString(),
            default => $date->copy()->startOfMonth()->format('Y-m'),
        };
    }

    private function statusSeries(Collection $statuses, array $labels): array
    {
        return collect($labels)->map(function (string $label, string $status) use ($statuses): array {
            $statusValue = $statuses->get($status);

            return [
                'label' => $label,
                'value' => (int) (is_object($statusValue) ? ($statusValue->total_count ?? 0) : ($statusValue ?? 0)),
            ];
        })->values()->all();
    }

    private function average(int|float $total, Carbon $start, Carbon $end): float
    {
        return round($total / max((int) $start->diffInDays($end) + 1, 1), 1);
    }

    private function peakLabel(Collection $rows): ?string
    {
        $peak = $rows->sortByDesc(fn ($row) => (float) $row->total)->first();

        return $peak ? Carbon::parse((string) $peak->bucket)->format('d/m/Y') : null;
    }

    private function peakValue(Collection $rows): int|float
    {
        return $this->numericValue((float) ($rows->max('total') ?? 0));
    }

    /** @return array<string, mixed> */
    private function insight(string $key, string $label, mixed $value, string $polarity = 'informational'): array
    {
        return compact('key', 'label', 'value', 'polarity');
    }

    private function percentageLabel(float $percentage): string
    {
        $formatted = number_format($percentage, 1, '.', '');
        $formatted = str_ends_with($formatted, '.0') ? substr($formatted, 0, -2) : $formatted;

        return $formatted.' % respecto al periodo anterior';
    }

    private function numericValue(float $value): int|float
    {
        return floor($value) === $value ? (int) $value : round($value, 2);
    }

    /** @return array<string, string> */
    private function appointmentStatusLabels(): array
    {
        return [
            'scheduled' => 'Programadas',
            'confirmed' => 'Confirmadas',
            'completed' => 'Completadas',
            'cancelled' => 'Canceladas',
            'no_show' => 'No asistió',
        ];
    }

    /** @return array<string, string> */
    private function paymentStatusLabels(): array
    {
        return [
            'paid' => 'Pagados',
            'pending' => 'Pendientes',
            'cancelled' => 'Cancelados',
            'refunded' => 'Reembolsados',
        ];
    }

    /** @return array<string, string> */
    private function paymentMethodLabels(): array
    {
        return [
            'cash' => 'Efectivo',
            'card' => 'Tarjeta',
            'transfer' => 'Transferencia',
            'other' => 'Otro',
        ];
    }
}
