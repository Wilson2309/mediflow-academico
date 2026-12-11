<?php

namespace App\Services\Statistics;

final class StatisticsChartSvgRenderer
{
    private const WIDTH = 960;

    private const HEIGHT = 350;

    private const PALETTE = ['#2563EB', '#10B981', '#F59E0B', '#EF4444', '#64748B'];

    /** @param array<int, array{label: mixed, value: mixed}> $series */
    public function render(string $chartType, array $series, string $label, bool $financial = false): string
    {
        $points = $this->normalizedSeries($series);

        if ($points === [] || max(array_column($points, 'value')) <= 0) {
            return '';
        }

        return match ($chartType) {
            'line' => $this->line($points, $label, $financial),
            'bar' => $this->bar($points, $label, $financial),
            'doughnut' => $this->doughnut($points, $label, $financial),
            default => '',
        };
    }

    /** @param array<int, array{label: string, value: float}> $points */
    private function line(array $points, string $label, bool $financial): string
    {
        [$left, $top, $width, $height, $max, $ticks] = $this->cartesianGeometry($points, $financial);
        $count = count($points);
        $step = $count > 1 ? $width / ($count - 1) : 0;
        $coordinates = [];
        $circles = [];

        foreach ($points as $index => $point) {
            $x = $count === 1 ? $left + ($width / 2) : $left + ($index * $step);
            $y = $top + $height - (($point['value'] / $max) * $height);
            $coordinates[] = ['x' => $x, 'y' => $y];
            $circles[] = '<circle cx="'.$this->decimal($x).'" cy="'.$this->decimal($y).'" r="3" fill="#2563EB" stroke="#FFFFFF" stroke-width="2" />';
        }

        $curve = $this->monotoneCurve($coordinates);
        $area = $curve === '' ? '' : '<path class="statistics-line-area" d="'.$this->areaPath($coordinates, $curve, $top + $height).'" fill="#2563EB" fill-opacity="0.12" />';
        $line = $curve === '' ? '' : '<path class="statistics-line-curve" d="'.$curve.'" fill="none" stroke="#2563EB" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />';

        return $this->svg(
            $label,
            $this->grid($left, $top, $width, $height, $max, $ticks, $financial)
            .$this->xLabels($points, $left, $top + $height, $width)
            .$area
            .$line
            .implode('', $circles),
        );
    }

    /** @param array<int, array{label: string, value: float}> $points */
    private function bar(array $points, string $label, bool $financial): string
    {
        [$left, $top, $width, $height, $max, $ticks] = $this->cartesianGeometry($points, $financial);
        $slot = $width / max(count($points), 1);
        $barWidth = max(2.0, min(54.0, $slot * 0.64));
        $bars = [];

        foreach ($points as $index => $point) {
            $barHeight = ($point['value'] / $max) * $height;
            $x = $left + ($index * $slot) + (($slot - $barWidth) / 2);
            $y = $top + $height - $barHeight;
            $bars[] = '<rect x="'.$this->decimal($x).'" y="'.$this->decimal($y).'" width="'.$this->decimal($barWidth).'" height="'.$this->decimal($barHeight).'" rx="6" fill="#2563EB" />';
        }

        return $this->svg(
            $label,
            $this->grid($left, $top, $width, $height, $max, $ticks, $financial)
            .$this->xLabels($points, $left, $top + $height, $width, true)
            .implode('', $bars),
        );
    }

    /** @param array<int, array{label: string, value: float}> $points */
    private function doughnut(array $points, string $label, bool $financial): string
    {
        $positive = array_values(array_filter($points, fn (array $point): bool => $point['value'] > 0));
        $total = array_sum(array_column($positive, 'value'));

        if ($total <= 0) {
            return '';
        }

        $centerX = 230.0;
        $centerY = 172.0;
        $outerRadius = 112.0;
        $innerRadius = 66.0;
        $segments = [];
        $legend = [];
        $angle = -90.0;

        foreach ($positive as $index => $point) {
            $color = self::PALETTE[$index % count(self::PALETTE)];
            $sweep = ($point['value'] / $total) * 360;

            if (count($positive) === 1) {
                $segments[] = '<circle cx="230" cy="172" r="112" fill="'.$color.'" />';
                $segments[] = '<circle cx="230" cy="172" r="66" fill="#FFFFFF" />';
            } else {
                $segments[] = '<path d="'.$this->ringPath($centerX, $centerY, $outerRadius, $innerRadius, $angle, $angle + $sweep).'" fill="'.$color.'" />';
            }

            $column = intdiv($index, 5);
            $row = $index % 5;
            $legendX = 500 + ($column * 230);
            $legendValueX = 700 + ($column * 230);
            $legendY = 88 + ($row * 42);
            $legend[] = '<rect x="'.$legendX.'" y="'.($legendY - 11).'" width="14" height="14" rx="3" fill="'.$color.'" />'
                .'<text x="'.($legendX + 25).'" y="'.$legendY.'" fill="#334155" font-size="13" font-family="DejaVu Sans, Arial, sans-serif">'
                .$this->escape($this->truncate($point['label'], 20)).'</text>'
                .'<text x="'.$legendValueX.'" y="'.$legendY.'" fill="#0F172A" font-size="13" font-weight="700" text-anchor="end" font-family="DejaVu Sans, Arial, sans-serif">'
                .$this->escape($this->formatValue($point['value'], $financial)).'</text>';
            $angle += $sweep;
        }

        $center = '<text x="230" y="168" fill="#64748B" font-size="12" text-anchor="middle" font-family="DejaVu Sans, Arial, sans-serif">Total</text>'
            .'<text x="230" y="192" fill="#0F172A" font-size="20" font-weight="700" text-anchor="middle" font-family="DejaVu Sans, Arial, sans-serif">'
            .$this->escape($this->formatValue($total, $financial)).'</text>';

        return $this->svg($label, implode('', $segments).$center.implode('', $legend));
    }

    /**
     * @param  array<int, array{label: string, value: float}>  $points
     * @return array{float, float, float, float, float, array<int, float>}
     */
    private function cartesianGeometry(array $points, bool $financial): array
    {
        $ticks = $this->niceTicks(max(max(array_column($points, 'value')), 1.0), $financial);

        return [72.0, 24.0, 858.0, 260.0, max($ticks), $ticks];
    }

    /** @param array<int, float> $ticks */
    private function grid(float $left, float $top, float $width, float $height, float $max, array $ticks, bool $financial): string
    {
        $output = '';

        foreach (array_reverse($ticks) as $tick) {
            $y = $top + $height - (($tick / $max) * $height);
            $output .= '<line x1="'.$this->decimal($left).'" y1="'.$this->decimal($y).'" x2="'.$this->decimal($left + $width).'" y2="'.$this->decimal($y).'" stroke="#94A3B8" stroke-opacity="0.18" stroke-width="1" />';
            $output .= '<text x="'.($left - 10).'" y="'.($y + 4).'" fill="#64748B" font-size="10" text-anchor="end" font-family="DejaVu Sans, Arial, sans-serif">'
                .$this->escape($this->formatAxisValue($tick, $financial)).'</text>';
        }

        return $output;
    }

    /** @param array<int, array{label: string, value: float}> $points */
    private function xLabels(array $points, float $left, float $baseline, float $width, bool $centered = false): string
    {
        $count = count($points);
        $visibleEvery = max(1, (int) ceil($count / 10));
        $slot = $width / max($count, 1);
        $step = $count > 1 ? $width / ($count - 1) : 0;
        $labels = [];

        foreach ($points as $index => $point) {
            if ($index % $visibleEvery !== 0 && $index !== $count - 1) {
                continue;
            }

            $x = $centered
                ? $left + ($index * $slot) + ($slot / 2)
                : ($count === 1 ? $left + ($width / 2) : $left + ($index * $step));
            $labels[] = '<text x="'.$this->decimal($x).'" y="'.($baseline + 22).'" fill="#64748B" font-size="10" text-anchor="middle" font-family="DejaVu Sans, Arial, sans-serif">'
                .$this->escape($this->truncate($this->formatSeriesLabel($point['label']), 16)).'</text>';
        }

        return implode('', $labels);
    }

    /** @param array<int, array{x: float, y: float}> $points */
    private function monotoneCurve(array $points): string
    {
        if (count($points) < 2) {
            return '';
        }

        $slopes = [];
        $tangents = array_fill(0, count($points), 0.0);

        for ($index = 0; $index < count($points) - 1; $index++) {
            $slopes[$index] = ($points[$index + 1]['y'] - $points[$index]['y'])
                / ($points[$index + 1]['x'] - $points[$index]['x']);
        }

        $tangents[0] = $slopes[0];
        $tangents[count($points) - 1] = $slopes[count($slopes) - 1];

        for ($index = 1; $index < count($points) - 1; $index++) {
            $previous = $slopes[$index - 1];
            $next = $slopes[$index];
            $tangents[$index] = $previous * $next <= 0 ? 0.0 : ($previous + $next) / 2;
        }

        foreach ($slopes as $index => $slope) {
            if ($slope == 0.0) {
                $tangents[$index] = 0.0;
                $tangents[$index + 1] = 0.0;

                continue;
            }

            $a = $tangents[$index] / $slope;
            $b = $tangents[$index + 1] / $slope;
            $sum = ($a * $a) + ($b * $b);

            if ($sum > 9.0) {
                $scale = 3.0 / sqrt($sum);
                $tangents[$index] = $scale * $a * $slope;
                $tangents[$index + 1] = $scale * $b * $slope;
            }
        }

        $path = 'M '.$this->decimal($points[0]['x']).' '.$this->decimal($points[0]['y']);

        for ($index = 0; $index < count($points) - 1; $index++) {
            $start = $points[$index];
            $end = $points[$index + 1];
            $deltaX = $end['x'] - $start['x'];
            $minimum = min($start['y'], $end['y']);
            $maximum = max($start['y'], $end['y']);
            $controlOneY = max($minimum, min($maximum, $start['y'] + (($tangents[$index] * $deltaX) / 3)));
            $controlTwoY = max($minimum, min($maximum, $end['y'] - (($tangents[$index + 1] * $deltaX) / 3)));

            $path .= ' C '.$this->decimal($start['x'] + ($deltaX / 3)).' '.$this->decimal($controlOneY)
                .', '.$this->decimal($end['x'] - ($deltaX / 3)).' '.$this->decimal($controlTwoY)
                .', '.$this->decimal($end['x']).' '.$this->decimal($end['y']);
        }

        return $path;
    }

    /** @param array<int, array{x: float, y: float}> $points */
    private function areaPath(array $points, string $curve, float $baseline): string
    {
        $start = $points[0];
        $curveAfterMove = preg_replace('/^M [^ ]+ [^ ]+/', '', $curve) ?? '';

        return 'M '.$this->decimal($start['x']).' '.$this->decimal($baseline)
            .' L '.$this->decimal($start['x']).' '.$this->decimal($start['y'])
            .$curveAfterMove
            .' L '.$this->decimal($points[array_key_last($points)]['x']).' '.$this->decimal($baseline).' Z';
    }

    /** @return array<int, float> */
    private function niceTicks(float $maximum, bool $financial): array
    {
        $step = ! $financial && $maximum <= 5 ? 1.0 : $this->niceStep($maximum / ($financial ? 4 : 5));
        $upper = ceil($maximum / $step) * $step;
        $ticks = [];

        for ($value = 0.0; $value <= $upper + ($step / 1000); $value += $step) {
            $ticks[] = round($value, 8);
        }

        return $ticks;
    }

    private function niceStep(float $rawStep): float
    {
        $exponent = floor(log10(max($rawStep, 1.0E-8)));
        $base = 10 ** $exponent;
        $fraction = $rawStep / $base;

        foreach ([1.0, 2.0, 5.0, 10.0] as $candidate) {
            if ($fraction <= $candidate) {
                return $candidate * $base;
            }
        }

        return 10.0 * $base;
    }

    private function formatSeriesLabel(string $label): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $label, $matches) === 1) {
            return $matches[3].'/'.$matches[2].'/'.$matches[1];
        }

        if (preg_match('/^(\d{4})-(\d{2})$/', $label, $matches) === 1) {
            $months = [
                '01' => 'ene', '02' => 'feb', '03' => 'mar', '04' => 'abr',
                '05' => 'may', '06' => 'jun', '07' => 'jul', '08' => 'ago',
                '09' => 'sept', '10' => 'oct', '11' => 'nov', '12' => 'dic',
            ];

            return ($months[$matches[2]] ?? $matches[2]).' '.$matches[1];
        }

        return $label;
    }

    private function ringPath(float $cx, float $cy, float $outer, float $inner, float $start, float $end): string
    {
        [$outerStartX, $outerStartY] = $this->polar($cx, $cy, $outer, $start);
        [$outerEndX, $outerEndY] = $this->polar($cx, $cy, $outer, $end);
        [$innerEndX, $innerEndY] = $this->polar($cx, $cy, $inner, $end);
        [$innerStartX, $innerStartY] = $this->polar($cx, $cy, $inner, $start);
        $largeArc = ($end - $start) > 180 ? 1 : 0;

        return 'M '.$this->decimal($outerStartX).' '.$this->decimal($outerStartY)
            .' A '.$outer.' '.$outer.' 0 '.$largeArc.' 1 '.$this->decimal($outerEndX).' '.$this->decimal($outerEndY)
            .' L '.$this->decimal($innerEndX).' '.$this->decimal($innerEndY)
            .' A '.$inner.' '.$inner.' 0 '.$largeArc.' 0 '.$this->decimal($innerStartX).' '.$this->decimal($innerStartY).' Z';
    }

    /** @return array{float, float} */
    private function polar(float $cx, float $cy, float $radius, float $angle): array
    {
        $radians = deg2rad($angle);

        return [$cx + ($radius * cos($radians)), $cy + ($radius * sin($radians))];
    }

    private function svg(string $label, string $content): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" width="'.self::WIDTH.'" height="'.self::HEIGHT.'" viewBox="0 0 '.self::WIDTH.' '.self::HEIGHT.'" preserveAspectRatio="xMidYMid meet" role="img" aria-label="'
            .$this->escape('Gráfica de '.$label).'">'
            .'<rect width="'.self::WIDTH.'" height="'.self::HEIGHT.'" rx="12" fill="#FFFFFF" />'
            .$content
            .'</svg>';
    }

    /** @param array<int, array{label: mixed, value: mixed}> $series
     * @return array<int, array{label: string, value: float}>
     */
    private function normalizedSeries(array $series): array
    {
        $normalized = [];

        foreach ($series as $point) {
            $value = is_numeric($point['value'] ?? null) ? (float) $point['value'] : 0.0;
            $normalized[] = [
                'label' => trim((string) ($point['label'] ?? '')),
                'value' => is_finite($value) ? max($value, 0.0) : 0.0,
            ];
        }

        return $normalized;
    }

    private function formatAxisValue(float $value, bool $financial): string
    {
        if ($financial) {
            return '$'.number_format($value, $value >= 1000 ? 0 : 2, ',', '.');
        }

        return number_format($value, $value === floor($value) ? 0 : 1, ',', '.');
    }

    private function formatValue(float $value, bool $financial): string
    {
        return $financial
            ? '$'.number_format($value, 2, ',', '.')
            : number_format($value, $value === floor($value) ? 0 : 2, ',', '.');
    }

    private function truncate(string $value, int $length): string
    {
        return mb_strlen($value) > $length ? mb_substr($value, 0, $length - 1).'…' : $value;
    }

    private function escape(string $value): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value) ?? '';
        $clean = preg_replace([
            '/<\s*\/?\s*(?:script|foreignObject)\b[^>]*>/iu',
            '/\bon[a-z]+\s*=/iu',
            '/javascript\s*:/iu',
        ], '', $clean) ?? '';

        return htmlspecialchars($clean, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private function decimal(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
