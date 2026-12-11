<?php

namespace App\Http\Controllers;

use App\Http\Requests\StatisticsRequest;
use App\Models\Clinic;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\BranchReadScope;
use App\Services\ClinicAccessResolver;
use App\Services\Statistics\ClinicStatisticsService;
use App\Services\Statistics\StatisticsChartSvgRenderer;
use App\Services\Statistics\StatisticsPeriodResolver;
use App\Support\Statistics\StatisticsIndicatorCatalog;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class StatisticsController extends Controller
{
    private BranchReadScope $branchScope;

    public function __construct(
        private readonly ClinicAccessResolver $resolver,
        private readonly StatisticsPeriodResolver $periodResolver,
        private readonly ClinicStatisticsService $statistics,
        private readonly StatisticsChartSvgRenderer $chartRenderer,
    ) {}

    public function index(Request $request): View
    {
        [$user, $clinicId] = $this->context($request);
        $indicators = $this->availableIndicators($user);
        abort_if($indicators === [], 403);

        $indicator = array_key_first($indicators);
        $metadata = $indicators[$indicator];
        $period = $this->periodResolver->resolve('this_month');
        $data = $this->statistics->build(
            $this->branchScope,
            $indicator,
            $period,
            $metadata['default_chart_type'],
        );

        return view('statistics.index', [
            ...$this->branchScope->viewData(),
            'indicators' => $indicators,
            'periods' => StatisticsIndicatorCatalog::periodKeys(),
            'statistics' => $data,
        ]);
    }

    public function data(StatisticsRequest $request): JsonResponse
    {
        [$user, $clinicId] = $this->context($request);
        $validated = $request->validated();
        $indicator = StatisticsIndicatorCatalog::find($validated['indicator']);

        abort_unless(
            $indicator && $this->resolver->allows($user, $indicator['permission']),
            403,
        );

        $period = $this->periodResolver->resolve(
            $validated['period'],
            $validated['start_date'] ?? null,
            $validated['end_date'] ?? null,
        );

        return response()->json([
            'indicators' => array_values($this->availableIndicators($user)),
            'data' => $this->statistics->build(
                $this->branchScope,
                $validated['indicator'],
                $period,
                $validated['chart_type'],
            ),
        ]);
    }

    public function printView(StatisticsRequest $request): View
    {
        $document = $this->documentData($request, false);
        $this->auditDocument('statistics.printed', 'print', $document);

        return view('statistics.print', $document);
    }

    public function exportPdf(StatisticsRequest $request): Response
    {
        $document = $this->documentData($request, true);
        $response = Pdf::loadView('statistics.print', $document)
            ->setPaper('a4', 'landscape')
            ->download($this->pdfFileName($document['statistics']['indicator'], $document['clinic'], $document['generatedAt']));

        $this->auditDocument('statistics.exported_pdf', 'pdf', $document);

        return $response;
    }

    /** @return array{User, int} */
    private function context(Request $request): array
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $this->branchScope = BranchReadScope::forRequest($request, 'statistics.view');

        return [$user, $this->branchScope->clinicId];
    }

    /** @return array<string, array<string, mixed>> */
    private function availableIndicators(User $user): array
    {
        return collect(StatisticsIndicatorCatalog::all())
            ->filter(fn (array $indicator) => $this->resolver->allows($user, $indicator['permission']))
            ->map(fn (array $indicator, string $key) => ['key' => $key, ...$indicator])
            ->all();
    }

    /** @return array<string, mixed> */
    private function documentData(StatisticsRequest $request, bool $forPdf): array
    {
        [$user, $clinicId] = $this->context($request);
        $validated = $request->validated();
        $indicator = StatisticsIndicatorCatalog::find($validated['indicator']);

        abort_unless(
            $indicator && $this->resolver->allows($user, $indicator['permission']),
            403,
        );

        $period = $this->periodResolver->resolve(
            $validated['period'],
            $validated['start_date'] ?? null,
            $validated['end_date'] ?? null,
        );
        $statistics = $this->statistics->build(
            $this->branchScope,
            $validated['indicator'],
            $period,
            $validated['chart_type'],
        );
        $clinic = Clinic::findOrFail($clinicId);
        $isCurrency = $statistics['indicator'] === 'income';
        $chartSvg = $statistics['empty'] ? '' : $this->chartRenderer->render(
            $statistics['chart_type'],
            $statistics['series'],
            $statistics['label'],
            $isCurrency,
        );
        $generatedAt = now(config('app.timezone', 'America/Guayaquil'));

        return [
            'forPdf' => $forPdf,
            'clinic' => $clinic,
            'statistics' => $statistics,
            'chartSvg' => $chartSvg,
            'chartImageSrc' => $forPdf && $chartSvg !== '' ? 'data:image/svg+xml;charset=utf-8,'.rawurlencode($chartSvg) : null,
            'logoSrc' => $this->clinicLogoSource($clinic, $forPdf),
            'periodLabel' => $this->periodLabel($statistics).' · '.$statistics['scope_label'],
            'summaryValue' => $this->formatNumber($statistics['summary']['current'], $isCurrency),
            'comparisonSymbol' => match ($statistics['summary']['trend']) {
                'up' => '↑',
                'down' => '↓',
                default => '—',
            },
            'formattedInsights' => $this->formattedInsights($statistics),
            'generatedAt' => $generatedAt,
            'generatedBy' => $user,
            'timezone' => config('app.timezone', 'America/Guayaquil'),
            'auditMetadata' => [
                'clinic_id' => $clinicId,
                'scope_mode' => $this->branchScope->mode,
                'requested_branch_id' => $this->branchScope->branchId,
                'indicator' => $statistics['indicator'],
                'period' => $statistics['period']['key'],
                'start_date' => $statistics['period']['start'],
                'end_date' => $statistics['period']['end'],
                'chart_type' => $statistics['chart_type'],
                'current_value' => $statistics['summary']['current'],
            ],
        ];
    }

    /** @param array<string, mixed> $document */
    private function auditDocument(string $action, string $format, array $document): void
    {
        AuditLogger::log($action, 'statistics', null, [], [
            ...$document['auditMetadata'],
            'format' => $format,
        ]);
    }

    private function clinicLogoSource(Clinic $clinic, bool $forPdf): ?string
    {
        $path = str_replace('\\', '/', trim((string) $clinic->logo_path));

        if ($path === '' || str_contains($path, '..') || str_starts_with($path, '/') || ! Storage::disk('public')->exists($path)) {
            return null;
        }

        return $forPdf
            ? Storage::disk('public')->path($path)
            : asset('storage/'.$path);
    }

    /** @param array<string, mixed> $statistics */
    private function periodLabel(array $statistics): string
    {
        if ($statistics['period']['key'] === 'custom') {
            return Carbon::parse($statistics['period']['start'])->format('d/m/Y')
                .' - '.Carbon::parse($statistics['period']['end'])->format('d/m/Y');
        }

        return [
            'last_7_days' => 'Últimos 7 días',
            'last_30_days' => 'Últimos 30 días',
            'this_month' => 'Este mes',
            'last_3_months' => 'Últimos 3 meses',
            'this_year' => 'Este año',
        ][$statistics['period']['key']] ?? $statistics['period']['label'];
    }

    /** @param array<string, mixed> $statistics
     * @return array<int, array{label: string, value: string}>
     */
    private function formattedInsights(array $statistics): array
    {
        return collect($statistics['insights'])
            ->take(4)
            ->map(fn (array $insight): array => [
                'label' => $insight['label'],
                'value' => $this->formatInsightValue($insight, $statistics['indicator']),
            ])
            ->values()
            ->all();
    }

    /** @param array<string, mixed> $insight */
    private function formatInsightValue(array $insight, string $indicator): string
    {
        $value = $insight['value'];

        if ($value === null || $value === '') {
            return 'Sin datos';
        }

        if (! is_numeric($value)) {
            return (string) $value;
        }

        if (in_array($insight['key'], ['paid_income', 'pending_amount'], true)
            || ($indicator === 'income' && $insight['key'] === 'daily_average')) {
            return $this->formatNumber((float) $value, true);
        }

        if (in_array($insight['key'], ['cancellation_rate', 'top_share'], true)) {
            return $this->formatNumber((float) $value, false).' %';
        }

        return $this->formatNumber((float) $value, false);
    }

    private function formatNumber(int|float $value, bool $financial): string
    {
        if ($financial) {
            return '$'.number_format((float) $value, 2, ',', '.');
        }

        $decimals = floor((float) $value) === (float) $value ? 0 : 2;

        return number_format((float) $value, $decimals, ',', '.');
    }

    private function pdfFileName(string $indicator, Clinic $clinic, Carbon $generatedAt): string
    {
        $clinicSlug = Str::slug($clinic->name) ?: 'clinica';

        return 'estadisticas-'.$indicator.'-'.$clinicSlug.'-'.$generatedAt->format('Y-m-d').'.pdf';
    }
}
