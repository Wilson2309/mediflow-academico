<?php

namespace Tests\Unit;

use App\Services\Statistics\StatisticsChartSvgRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StatisticsChartSvgRendererTest extends TestCase
{
    #[DataProvider('chartTypes')]
    public function test_it_renders_supported_chart_types(string $chartType): void
    {
        $svg = (new StatisticsChartSvgRenderer)->render($chartType, [
            ['label' => 'Primero', 'value' => 10],
            ['label' => 'Segundo', 'value' => 25.75],
            ['label' => 'Tercero', 'value' => 1000000],
        ], 'Consultas');

        $this->assertStringStartsWith('<svg', $svg);
        $this->assertStringContainsString('</svg>', $svg);
        $this->assertStringContainsString('width="960" height="350" viewBox="0 0 960 350" preserveAspectRatio="xMidYMid meet"', $svg);
        $this->assertStringNotContainsString('NaN', $svg);
        $this->assertStringNotContainsString('Infinity', $svg);
        $this->assertStringNotContainsString('INF', $svg);
    }

    public function test_line_chart_uses_a_monotone_curve_with_a_subtle_area_and_human_labels(): void
    {
        $svg = (new StatisticsChartSvgRenderer)->render('line', [
            ['label' => '2026-01', 'value' => 0],
            ['label' => '2026-02', 'value' => 0],
            ['label' => '2026-03', 'value' => 2],
            ['label' => '2026-08', 'value' => 0],
        ], 'Consultas');

        $this->assertStringContainsString('<path class="statistics-line-curve"', $svg);
        $this->assertStringContainsString('<path class="statistics-line-area"', $svg);
        $this->assertStringContainsString('fill-opacity="0.12"', $svg);
        $this->assertStringContainsString('ene 2026', $svg);
        $this->assertStringContainsString('feb 2026', $svg);
        $this->assertStringContainsString('ago 2026', $svg);
        $this->assertStringNotContainsString('2026-01</text>', $svg);
        $this->assertStringNotContainsString('0,4</text>', $svg);
        $this->assertStringContainsString('>0</text>', $svg);
        $this->assertStringContainsString('>1</text>', $svg);
        $this->assertStringContainsString('>2</text>', $svg);
    }

    public function test_monotone_curve_control_points_do_not_overshoot_each_segment(): void
    {
        $svg = (new StatisticsChartSvgRenderer)->render('line', [
            ['label' => '2026-01', 'value' => 0],
            ['label' => '2026-02', 'value' => 0],
            ['label' => '2026-03', 'value' => 0],
            ['label' => '2026-04', 'value' => 0],
            ['label' => '2026-05', 'value' => 0],
            ['label' => '2026-06', 'value' => 2],
            ['label' => '2026-07', 'value' => 0],
            ['label' => '2026-08', 'value' => 0],
        ], 'Consultas');

        preg_match('/<path class="statistics-line-curve" d="([^"]+)"/', $svg, $pathMatch);
        $this->assertArrayHasKey(1, $pathMatch);
        preg_match('/^M [^ ]+ ([^ ]+)/', $pathMatch[1], $startMatch);
        preg_match_all('/C [^ ]+ ([^,]+), [^ ]+ ([^,]+), [^ ]+ ([^ ]+)/', $pathMatch[1], $segments, PREG_SET_ORDER);
        $this->assertCount(7, $segments);

        $startY = (float) $startMatch[1];
        foreach ($segments as $segment) {
            $controlOneY = (float) $segment[1];
            $controlTwoY = (float) $segment[2];
            $endY = (float) $segment[3];
            $minimum = min($startY, $endY);
            $maximum = max($startY, $endY);

            $this->assertGreaterThanOrEqual($minimum, $controlOneY);
            $this->assertLessThanOrEqual($maximum, $controlOneY);
            $this->assertGreaterThanOrEqual($minimum, $controlTwoY);
            $this->assertLessThanOrEqual($maximum, $controlTwoY);
            $startY = $endY;
        }
    }

    public function test_financial_axis_uses_valid_nice_ticks_without_invalid_values(): void
    {
        $svg = (new StatisticsChartSvgRenderer)->render('line', [
            ['label' => '2026-01', 'value' => 1200.50],
            ['label' => '2026-02', 'value' => 8925.75],
            ['label' => '2026-03', 'value' => 4310.25],
        ], 'Ingresos', true);

        $this->assertStringContainsString('$', $svg);
        $this->assertStringNotContainsString('NaN', $svg);
        $this->assertStringNotContainsString('Infinity', $svg);
        $this->assertStringNotContainsString('INF', $svg);
    }

    public function test_it_escapes_labels_and_never_emits_executable_svg_content(): void
    {
        $svg = (new StatisticsChartSvgRenderer)->render('bar', [
            ['label' => '<script>alert(1)</script><foreignObject onload="bad()">javascript:', 'value' => 12],
        ], '<script onclick="bad()">Estadísticas</script>');

        $this->assertStringNotContainsString('<script', $svg);
        $this->assertStringNotContainsString('<foreignObject', $svg);
        $this->assertStringNotContainsString('javascript:', $svg);
        $this->assertStringNotContainsString('onload=', $svg);
        $this->assertStringNotContainsString('onclick=', $svg);
        $this->assertStringContainsString('alert(1', $svg);
    }

    public function test_it_handles_single_zero_and_non_finite_values_without_invalid_output(): void
    {
        $renderer = new StatisticsChartSvgRenderer;

        $single = $renderer->render('line', [['label' => 'Único', 'value' => 4.5]], 'Consultas');
        $this->assertStringContainsString('<circle', $single);

        $this->assertSame('', $renderer->render('doughnut', [
            ['label' => 'Cero', 'value' => 0],
            ['label' => 'Infinito', 'value' => INF],
            ['label' => 'No numérico', 'value' => 'invalid'],
        ], 'Pagos'));
    }

    /** @return array<string, array{string}> */
    public static function chartTypes(): array
    {
        return [
            'line' => ['line'],
            'bar' => ['bar'],
            'doughnut' => ['doughnut'],
        ];
    }
}
