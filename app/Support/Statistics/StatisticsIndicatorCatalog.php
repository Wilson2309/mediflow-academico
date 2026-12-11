<?php

namespace App\Support\Statistics;

final class StatisticsIndicatorCatalog
{
    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return [
            'consultations' => self::indicator(
                'Consultas',
                'reports.clinical',
                ['line', 'bar'],
                'line',
                'informational',
                false,
                'Consultas registradas durante el periodo seleccionado.',
            ),
            'appointments' => self::indicator(
                'Citas',
                'reports.appointments',
                ['bar', 'line', 'doughnut'],
                'bar',
                'informational',
                false,
                'Citas y estados registrados durante el periodo seleccionado.',
            ),
            'patients' => self::indicator(
                'Pacientes',
                'reports.patients',
                ['bar', 'line'],
                'bar',
                'informational',
                false,
                'Pacientes nuevos registrados durante el periodo seleccionado.',
            ),
            'doctors' => self::indicator(
                'Médicos',
                'reports.doctors',
                ['bar'],
                'bar',
                'informational',
                false,
                'Actividad médica agregada a partir de consultas registradas.',
            ),
            'services' => self::indicator(
                'Servicios',
                'reports.services',
                ['bar', 'doughnut'],
                'bar',
                'informational',
                false,
                'Servicios utilizados en las citas del periodo seleccionado.',
            ),
            'income' => self::indicator(
                'Ingresos',
                'reports.financial',
                ['line', 'bar'],
                'line',
                'higher_is_better',
                true,
                'Ingresos correspondientes a pagos actualmente pagados.',
            ),
            'payments' => self::indicator(
                'Pagos',
                'reports.financial',
                ['doughnut', 'bar'],
                'doughnut',
                'informational',
                true,
                'Distribución agregada de pagos por estado durante el periodo.',
            ),
        ];
    }

    /** @return array<string, mixed>|null */
    public static function find(string $key): ?array
    {
        $indicator = self::all()[$key] ?? null;

        return $indicator ? ['key' => $key, ...$indicator] : null;
    }

    /** @return array<int, string> */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    /** @return array<int, string> */
    public static function periodKeys(): array
    {
        return ['last_7_days', 'last_30_days', 'this_month', 'last_3_months', 'this_year', 'custom'];
    }

    /** @return array<string, mixed> */
    private static function indicator(
        string $label,
        string $permission,
        array $allowedChartTypes,
        string $defaultChartType,
        string $polarity,
        bool $financial,
        string $description,
    ): array {
        return [
            'label' => $label,
            'permission' => $permission,
            'allowed_chart_types' => $allowedChartTypes,
            'default_chart_type' => $defaultChartType,
            'polarity' => $polarity,
            'financial' => $financial,
            'description' => $description,
        ];
    }
}
