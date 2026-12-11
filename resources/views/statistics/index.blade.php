<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="text-sm font-semibold uppercase tracking-wide text-[#2563EB]">MediFlow</p>
            <h1 class="mt-2 text-2xl font-bold tracking-tight text-[#0F172A] sm:text-3xl">Estadísticas</h1>
            <p class="mt-2 max-w-3xl text-sm leading-6 text-[#475569]">Visualiza el comportamiento de tu clínica a partir de los datos registrados.</p>
            <p class="mt-1 text-xs font-medium text-[#64748B]">Los datos corresponden a la clínica activa.</p>
        </div>
    </x-slot>

    @php
        $periodLabels = [
            'last_7_days' => 'Últimos 7 días',
            'last_30_days' => 'Últimos 30 días',
            'this_month' => 'Este mes',
            'last_3_months' => 'Últimos 3 meses',
            'this_year' => 'Este año',
            'custom' => 'Personalizado',
        ];
        $statisticsConfig = [
            'url' => route('statistics.data'),
            'pdfUrl' => route('statistics.export.pdf'),
            'printUrl' => route('statistics.print'),
            'indicators' => array_values($indicators),
            'periods' => collect($periods)->map(
                fn (string $period) => ['key' => $period, 'label' => $periodLabels[$period] ?? $period]
            )->values()->all(),
            'initial' => $statistics,
        ];
    @endphp

    <div data-statistics-root class="space-y-6">
        <script type="application/json" data-statistics-config>@json($statisticsConfig, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)</script>

        <div class="flex flex-col gap-2 sm:flex-row sm:justify-end">
            <a data-statistics-print target="_blank" rel="noopener noreferrer" class="inline-flex w-full items-center justify-center gap-2 rounded-lg border border-[#CBD5E1] bg-white px-4 py-2.5 text-sm font-semibold text-[#334155] transition hover:border-[#2563EB] hover:text-[#2563EB] focus:outline-none focus:ring-2 focus:ring-[#2563EB] focus:ring-offset-2 sm:w-auto">
                <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 9V3.75h12V9m-12 8.25h12V21H6v-3.75ZM5.25 9h13.5A2.25 2.25 0 0 1 21 11.25v3A2.25 2.25 0 0 1 18.75 16.5H18v-2.25H6v2.25h-.75A2.25 2.25 0 0 1 3 14.25v-3A2.25 2.25 0 0 1 5.25 9Z" />
                </svg>
                Imprimir
            </a>
            <a data-statistics-pdf class="inline-flex w-full items-center justify-center gap-2 rounded-lg bg-[#2563EB] px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-[#2563EB] focus:ring-offset-2 sm:w-auto">
                <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 3v11.25m0 0 4.25-4.25M12 14.25 7.75 10M5.25 20.25h13.5" />
                </svg>
                Descargar PDF
            </a>
        </div>

        <section class="rounded-xl border border-[#E2E8F0] bg-white p-4 shadow-sm sm:p-5">
            <form data-statistics-filters class="grid gap-4 md:grid-cols-2 xl:grid-cols-3" novalidate>
                <x-branch-read-filter :scope="$branchScope" />
                <div>
                    <label for="statistics-indicator" class="mb-2 block text-sm font-semibold text-[#0F172A]">Indicador</label>
                    <select id="statistics-indicator" data-indicator name="indicator" class="w-full rounded-lg border-[#CBD5E1] bg-white text-sm focus:border-[#2563EB] focus:ring-[#2563EB]">
                        @foreach ($indicators as $indicator)
                            <option value="{{ $indicator['key'] }}" @selected($indicator['key'] === $statistics['indicator'])>{{ $indicator['label'] }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="statistics-period" class="mb-2 block text-sm font-semibold text-[#0F172A]">Periodo</label>
                    <select id="statistics-period" data-period name="period" class="w-full rounded-lg border-[#CBD5E1] bg-white text-sm focus:border-[#2563EB] focus:ring-[#2563EB]">
                        @foreach ($periods as $period)
                            <option value="{{ $period }}" @selected($period === $statistics['period']['key'])>{{ $periodLabels[$period] ?? $period }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="statistics-chart-type" class="mb-2 block text-sm font-semibold text-[#0F172A]">Tipo de gráfica</label>
                    <select id="statistics-chart-type" data-chart-type name="chart_type" class="w-full rounded-lg border-[#CBD5E1] bg-white text-sm focus:border-[#2563EB] focus:ring-[#2563EB]">
                        @foreach ($indicators[$statistics['indicator']]['allowed_chart_types'] as $chartType)
                            <option value="{{ $chartType }}" @selected($chartType === $statistics['chart_type'])>{{ ['line' => 'Líneas', 'bar' => 'Barras', 'doughnut' => 'Dona'][$chartType] }}</option>
                        @endforeach
                    </select>
                </div>

                <div data-custom-dates class="hidden md:col-span-2 xl:col-span-3">
                    <div class="grid gap-4 sm:grid-cols-2 xl:max-w-2xl">
                        <div>
                            <label for="statistics-start-date" class="mb-2 block text-sm font-semibold text-[#0F172A]">Desde</label>
                            <input id="statistics-start-date" data-start-date name="start_date" type="date" class="w-full rounded-lg border-[#CBD5E1] text-sm focus:border-[#2563EB] focus:ring-[#2563EB]">
                        </div>
                        <div>
                            <label for="statistics-end-date" class="mb-2 block text-sm font-semibold text-[#0F172A]">Hasta</label>
                            <input id="statistics-end-date" data-end-date name="end_date" type="date" class="w-full rounded-lg border-[#CBD5E1] text-sm focus:border-[#2563EB] focus:ring-[#2563EB]">
                        </div>
                    </div>
                    <button type="submit" data-apply-custom class="mt-4 inline-flex w-full items-center justify-center rounded-lg bg-[#2563EB] px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-[#2563EB] focus:ring-offset-2 sm:w-auto">Aplicar periodo</button>
                </div>
                <p data-filter-error class="hidden text-sm font-medium text-[#B91C1C] md:col-span-2 xl:col-span-3" role="alert"></p>
            </form>
        </section>

        <section data-statistics-panel class="overflow-hidden rounded-xl border border-[#E2E8F0] bg-white shadow-sm" aria-busy="false">
            <div class="border-b border-[#E2E8F0] px-4 py-5 sm:px-6">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div>
                        <h2 data-panel-title class="text-xl font-bold text-[#0F172A]">{{ $statistics['label'] }}</h2>
                        <p data-panel-description class="mt-1 max-w-3xl text-sm leading-6 text-[#475569]">{{ $statistics['description'] }}</p>
                    </div>
                    <span data-period-label class="inline-flex w-fit shrink-0 rounded-full bg-[#2563EB]/10 px-3 py-1 text-xs font-semibold text-[#2563EB]">{{ $periodLabels[$statistics['period']['key']] ?? $statistics['period']['label'] }}</span>
                </div>
            </div>

            <div data-loading-state class="hidden px-4 py-12 sm:px-6" role="status" aria-live="polite">
                <div class="mx-auto max-w-3xl animate-pulse space-y-6">
                    <div class="h-9 w-56 max-w-full rounded bg-slate-200"></div>
                    <div class="h-72 rounded-xl bg-slate-100"></div>
                </div>
                <p class="mt-5 text-center text-sm font-medium text-[#475569]">Cargando estadísticas...</p>
            </div>

            <div data-error-state class="hidden px-4 py-12 text-center sm:px-6" role="alert">
                <span class="mx-auto grid h-12 w-12 place-items-center rounded-full bg-[#FEF2F2] text-[#EF4444]">
                    <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4.5m0 3h.01M10.1 4.6 2.8 17.25A1.5 1.5 0 0 0 4.1 19.5h15.8a1.5 1.5 0 0 0 1.3-2.25L13.9 4.6a1.5 1.5 0 0 0-2.6 0Z" /></svg>
                </span>
                <p data-error-message class="mt-4 text-sm font-semibold text-[#0F172A]">No pudimos cargar las estadísticas. Intenta nuevamente.</p>
                <button type="button" data-retry class="mt-5 inline-flex items-center justify-center rounded-lg border border-[#CBD5E1] bg-white px-4 py-2 text-sm font-semibold text-[#2563EB] transition hover:border-[#2563EB] hover:bg-blue-50 focus:outline-none focus:ring-2 focus:ring-[#2563EB] focus:ring-offset-2">Reintentar</button>
            </div>

            <div data-empty-state class="{{ $statistics['empty'] ? '' : 'hidden' }} px-4 py-14 text-center sm:px-6">
                <span class="mx-auto grid h-14 w-14 place-items-center rounded-full bg-[#EFF6FF] text-[#2563EB]">
                    <svg class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4.5 19.5h15M7.5 16.5v-4.25m4.5 4.25V8m4.5 8.5V5.5" /></svg>
                </span>
                <h3 class="mt-4 text-base font-bold text-[#0F172A]">No hay datos registrados para este periodo.</h3>
                <p class="mt-2 text-sm text-[#475569]">Prueba seleccionando otro periodo.</p>
            </div>

            <div data-statistics-content class="{{ $statistics['empty'] ? 'hidden' : '' }} p-4 sm:p-6">
                <div class="flex flex-col gap-3 border-b border-[#E2E8F0] pb-5 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wide text-[#64748B]">Resumen del periodo</p>
                        <p data-summary-current class="mt-2 text-2xl font-extrabold tracking-tight text-[#0F172A] sm:text-3xl"></p>
                    </div>
                    <div data-summary-variation class="inline-flex w-fit items-center gap-2 rounded-full px-3 py-1.5 text-sm font-semibold">
                        <span data-trend-icon aria-hidden="true">—</span>
                        <span data-variation-label>{{ $statistics['summary']['label'] }}</span>
                    </div>
                </div>
                <div class="relative mt-6 h-80 w-full sm:h-[22rem] lg:h-96">
                    <canvas data-statistics-chart role="img" aria-label="Gráfica de estadísticas para el periodo seleccionado"></canvas>
                </div>
                <div data-insights class="mt-6 grid gap-3 sm:grid-cols-2 xl:grid-cols-4"></div>
            </div>
        </section>
    </div>

    @vite('resources/js/statistics/index.js')
</x-app-layout>
