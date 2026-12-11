<?php

namespace App\Services\Statistics;

use Carbon\Carbon;
use InvalidArgumentException;

final class StatisticsPeriodResolver
{
    /** @return array<string, mixed> */
    public function resolve(
        string $period,
        ?string $startDate = null,
        ?string $endDate = null,
        ?Carbon $now = null,
    ): array {
        $timezone = config('app.timezone', 'America/Guayaquil');
        $today = ($now ?? now($timezone))->copy()->timezone($timezone)->startOfDay();

        [$start, $end, $previousStart, $previousEnd] = match ($period) {
            'last_7_days' => $this->rollingDays($today, 7),
            'last_30_days' => $this->rollingDays($today, 30),
            'this_month' => $this->thisMonth($today),
            'last_3_months' => $this->lastThreeMonths($today),
            'this_year' => $this->thisYear($today),
            'custom' => $this->custom($startDate, $endDate, $timezone),
            default => throw new InvalidArgumentException('Unsupported statistics period.'),
        };

        return [
            'key' => $period,
            'start' => $start,
            'end' => $end,
            'label' => $start->format('d/m/Y').' - '.$end->format('d/m/Y'),
            'comparison' => [
                'start' => $previousStart,
                'end' => $previousEnd,
                'label' => $previousStart->format('d/m/Y').' - '.$previousEnd->format('d/m/Y'),
            ],
            'days' => (int) $start->diffInDays($end) + 1,
            'timezone' => $timezone,
        ];
    }

    /** @return array{Carbon, Carbon, Carbon, Carbon} */
    private function rollingDays(Carbon $today, int $days): array
    {
        $start = $today->copy()->subDays($days - 1)->startOfDay();
        $end = $today->copy()->endOfDay();

        return [$start, $end, ...$this->immediatelyPrevious($start, $days)];
    }

    /** @return array{Carbon, Carbon, Carbon, Carbon} */
    private function thisMonth(Carbon $today): array
    {
        $start = $today->copy()->startOfMonth()->startOfDay();
        $end = $today->copy()->endOfDay();
        $elapsedDays = (int) $start->diffInDays($today) + 1;
        $previousStart = $start->copy()->subMonthNoOverflow()->startOfMonth()->startOfDay();
        $previousEnd = $previousStart->copy()
            ->addDays($elapsedDays - 1)
            ->min($previousStart->copy()->endOfMonth())
            ->endOfDay();

        return [$start, $end, $previousStart, $previousEnd];
    }

    /** @return array{Carbon, Carbon, Carbon, Carbon} */
    private function lastThreeMonths(Carbon $today): array
    {
        $start = $today->copy()->subMonthsNoOverflow(3)->addDay()->startOfDay();
        $end = $today->copy()->endOfDay();
        $days = (int) $start->diffInDays($end) + 1;

        return [$start, $end, ...$this->immediatelyPrevious($start, $days)];
    }

    /** @return array{Carbon, Carbon, Carbon, Carbon} */
    private function thisYear(Carbon $today): array
    {
        $start = $today->copy()->startOfYear()->startOfDay();
        $end = $today->copy()->endOfDay();
        $previousStart = $start->copy()->subYear()->startOfYear()->startOfDay();
        $previousEnd = $today->copy()->subYearNoOverflow()->endOfDay();

        return [$start, $end, $previousStart, $previousEnd];
    }

    /** @return array{Carbon, Carbon, Carbon, Carbon} */
    private function custom(?string $startDate, ?string $endDate, string $timezone): array
    {
        if (! $startDate || ! $endDate) {
            throw new InvalidArgumentException('Custom statistics periods require both dates.');
        }

        $start = Carbon::parse($startDate, $timezone)->startOfDay();
        $end = Carbon::parse($endDate, $timezone)->endOfDay();

        if ($end->lt($start)) {
            throw new InvalidArgumentException('The end date must not precede the start date.');
        }

        $days = (int) $start->diffInDays($end) + 1;

        if ($days > 366) {
            throw new InvalidArgumentException('Custom statistics periods may not exceed 366 days.');
        }

        return [$start, $end, ...$this->immediatelyPrevious($start, $days)];
    }

    /** @return array{Carbon, Carbon} */
    private function immediatelyPrevious(Carbon $currentStart, int $days): array
    {
        $previousEnd = $currentStart->copy()->subDay()->endOfDay();
        $previousStart = $previousEnd->copy()->subDays($days - 1)->startOfDay();

        return [$previousStart, $previousEnd];
    }
}
