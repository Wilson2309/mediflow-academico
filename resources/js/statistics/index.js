import Chart from 'chart.js/auto';

const CHART_TYPE_LABELS = {
    line: 'Líneas',
    bar: 'Barras',
    doughnut: 'Dona',
};

const PANEL_TITLES = {
    consultations: 'Consultas registradas',
    appointments: 'Citas',
    patients: 'Pacientes nuevos',
    doctors: 'Actividad médica',
    services: 'Servicios utilizados',
    income: 'Ingresos pagados',
    payments: 'Pagos por estado',
};

const SUMMARY_UNITS = {
    consultations: 'consultas',
    appointments: 'citas',
    patients: 'pacientes nuevos',
    doctors: 'consultas',
    services: 'citas con servicio',
    payments: 'pagos',
};

const MONEY_INSIGHTS = new Set(['paid_income', 'pending_amount']);
const PERCENT_INSIGHTS = new Set(['cancellation_rate', 'top_share']);
const DOUGHNUT_COLORS = ['#2563EB', '#38BDF8', '#10B981', '#F59E0B', '#EF4444', '#64748B'];

const numberFormatter = new Intl.NumberFormat('es-EC', {
    maximumFractionDigits: 2,
});

const currencyFormatter = new Intl.NumberFormat('es-EC', {
    style: 'currency',
    currency: 'USD',
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

const dateFormatter = new Intl.DateTimeFormat('es-EC', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
});

document.querySelectorAll('[data-statistics-root]').forEach(initializeStatistics);

function initializeStatistics(root) {
    const configNode = root.querySelector('[data-statistics-config]');
    if (!configNode) return;

    let config;
    try {
        config = JSON.parse(configNode.textContent);
    } catch {
        return;
    }

    const indicators = new Map(config.indicators.map((indicator) => [indicator.key, indicator]));
    const elements = {
        form: root.querySelector('[data-statistics-filters]'),
        indicator: root.querySelector('[data-indicator]'),
        period: root.querySelector('[data-period]'),
        chartType: root.querySelector('[data-chart-type]'),
        customDates: root.querySelector('[data-custom-dates]'),
        startDate: root.querySelector('[data-start-date]'),
        endDate: root.querySelector('[data-end-date]'),
        applyCustom: root.querySelector('[data-apply-custom]'),
        filterError: root.querySelector('[data-filter-error]'),
        panel: root.querySelector('[data-statistics-panel]'),
        panelTitle: root.querySelector('[data-panel-title]'),
        panelDescription: root.querySelector('[data-panel-description]'),
        periodLabel: root.querySelector('[data-period-label]'),
        loading: root.querySelector('[data-loading-state]'),
        empty: root.querySelector('[data-empty-state]'),
        error: root.querySelector('[data-error-state]'),
        errorMessage: root.querySelector('[data-error-message]'),
        retry: root.querySelector('[data-retry]'),
        content: root.querySelector('[data-statistics-content]'),
        summaryCurrent: root.querySelector('[data-summary-current]'),
        summaryVariation: root.querySelector('[data-summary-variation]'),
        trendIcon: root.querySelector('[data-trend-icon]'),
        variationLabel: root.querySelector('[data-variation-label]'),
        canvas: root.querySelector('[data-statistics-chart]'),
        insights: root.querySelector('[data-insights]'),
        printAction: root.querySelector('[data-statistics-print]'),
        pdfAction: root.querySelector('[data-statistics-pdf]'),
    };

    let chart = null;
    let requestController = null;
    let lastRequestKey = null;
    let customApplied = false;

    elements.indicator.addEventListener('change', () => {
        syncChartTypes(true);
        syncDocumentUrls();
        loadStatistics();
    });

    elements.period.addEventListener('change', () => {
        const custom = elements.period.value === 'custom';
        customApplied = false;
        elements.customDates.classList.toggle('hidden', !custom);
        clearFilterError();
        syncDocumentUrls();

        if (!custom) loadStatistics();
    });

    elements.chartType.addEventListener('change', () => {
        syncDocumentUrls();
        loadStatistics();
    });

    elements.form.querySelectorAll('[name=scope], [name=branch_id]').forEach((element) => {
        element.addEventListener('change', () => {
            // Read the selected mode directly; Alpine updates disabled fields separately.
            syncDocumentUrls();
            loadStatistics();
        });
    });

    elements.form.addEventListener('submit', (event) => {
        event.preventDefault();
        if (elements.period.value !== 'custom' || validateCustomDates()) {
            customApplied = elements.period.value === 'custom';
            syncDocumentUrls();
            loadStatistics();
        }
    });

    [elements.startDate, elements.endDate].forEach((element) => {
        element.addEventListener('change', () => {
            customApplied = false;
            clearFilterError();
            syncDocumentUrls();
        });
    });
    elements.retry.addEventListener('click', () => loadStatistics(true));

    syncDocumentUrls();
    renderStatistics(config.initial);
    window.addEventListener('pagehide', destroyChart, { once: true });

    function selectedIndicator() {
        return indicators.get(elements.indicator.value);
    }

    function syncChartTypes(useDefault = false) {
        const indicator = selectedIndicator();
        const current = elements.chartType.value;
        const next = useDefault || !indicator.allowed_chart_types.includes(current)
            ? indicator.default_chart_type
            : current;

        elements.chartType.textContent = '';
        indicator.allowed_chart_types.forEach((type) => {
            const option = document.createElement('option');
            option.value = type;
            option.textContent = CHART_TYPE_LABELS[type];
            option.selected = type === next;
            elements.chartType.append(option);
        });
    }

    function customDatesAreValid() {
        const start = elements.startDate.value;
        const end = elements.endDate.value;

        if (!start || !end || start > end) return false;

        const startParts = start.split('-').map(Number);
        const endParts = end.split('-').map(Number);
        const startUtc = Date.UTC(startParts[0], startParts[1] - 1, startParts[2]);
        const endUtc = Date.UTC(endParts[0], endParts[1] - 1, endParts[2]);
        const days = Math.floor((endUtc - startUtc) / 86400000) + 1;

        return Number.isFinite(days) && days >= 1 && days <= 366;
    }

    function selectedParameters() {
        const parameters = new URLSearchParams({
            indicator: elements.indicator.value,
            period: elements.period.value,
            chart_type: elements.chartType.value,
        });

        const scope = elements.form.querySelector('[name=scope]').value;
        parameters.set('scope', scope);
        const branchId = elements.form.querySelector('[name=branch_id]').value;
        if (['branch', 'historical'].includes(scope) && branchId) {
            parameters.set('branch_id', branchId);
        }

        if (elements.period.value === 'custom' && customDatesAreValid()) {
            parameters.set('start_date', elements.startDate.value);
            parameters.set('end_date', elements.endDate.value);
        }

        return parameters;
    }

    function syncDocumentUrls() {
        const customReady = elements.period.value !== 'custom'
            || (customApplied && customDatesAreValid());
        const parameters = selectedParameters();

        [
            [elements.printAction, config.printUrl],
            [elements.pdfAction, config.pdfUrl],
        ].forEach(([action, baseUrl]) => {
            if (!customReady) {
                action.removeAttribute('href');
                action.setAttribute('aria-disabled', 'true');
                action.setAttribute('tabindex', '-1');
                return;
            }

            const url = new URL(baseUrl, window.location.origin);
            url.search = parameters.toString();
            action.href = url.toString();
            action.removeAttribute('aria-disabled');
            action.removeAttribute('tabindex');
        });
    }

    function validateCustomDates() {
        clearFilterError();
        const start = elements.startDate.value;
        const end = elements.endDate.value;

        if (!start || !end) {
            showFilterError('Selecciona las fechas Desde y Hasta.');
            return false;
        }

        if (start > end) {
            showFilterError('La fecha Hasta debe ser igual o posterior a la fecha Desde.');
            return false;
        }

        const startParts = start.split('-').map(Number);
        const endParts = end.split('-').map(Number);
        const startUtc = Date.UTC(startParts[0], startParts[1] - 1, startParts[2]);
        const endUtc = Date.UTC(endParts[0], endParts[1] - 1, endParts[2]);
        const days = Math.floor((endUtc - startUtc) / 86400000) + 1;

        if (days > 366) {
            showFilterError('El rango personalizado no puede superar 366 días.');
            return false;
        }

        return true;
    }

    function showFilterError(message) {
        elements.filterError.textContent = message;
        elements.filterError.classList.remove('hidden');
        elements.startDate.setAttribute('aria-invalid', 'true');
        elements.endDate.setAttribute('aria-invalid', 'true');
    }

    function clearFilterError() {
        elements.filterError.textContent = '';
        elements.filterError.classList.add('hidden');
        elements.startDate.removeAttribute('aria-invalid');
        elements.endDate.removeAttribute('aria-invalid');
    }

    async function loadStatistics(force = false) {
        if (elements.period.value === 'custom' && !validateCustomDates()) return;

        const parameters = selectedParameters();

        const requestKey = parameters.toString();
        if (!force && requestKey === lastRequestKey) return;
        lastRequestKey = requestKey;

        requestController?.abort();
        requestController = new AbortController();
        setLoading(true);

        try {
            const url = new URL(config.url, window.location.origin);
            url.search = parameters.toString();

            const response = await fetch(url, {
                method: 'GET',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                signal: requestController.signal,
            });
            const payload = await response.json().catch(() => null);

            if (!response.ok) {
                const error = new Error('Statistics request failed');
                error.status = response.status;
                error.payload = payload;
                throw error;
            }

            renderStatistics(payload.data);
        } catch (error) {
            if (error.name === 'AbortError') return;
            lastRequestKey = null;
            showError(error);
        } finally {
            setLoading(false);
        }
    }

    function setLoading(loading) {
        elements.panel.setAttribute('aria-busy', String(loading));
        setFiltersDisabled(loading);

        if (loading) {
            destroyChart();
            elements.loading.classList.remove('hidden');
            elements.empty.classList.add('hidden');
            elements.error.classList.add('hidden');
            elements.content.classList.add('hidden');
        } else {
            elements.loading.classList.add('hidden');
        }
    }

    function setFiltersDisabled(disabled) {
        [
            elements.indicator,
            elements.period,
            elements.chartType,
            elements.startDate,
            elements.endDate,
            elements.applyCustom,
        ].forEach((element) => {
            element.disabled = disabled;
        });
    }

    function showError(error) {
        let message = 'No pudimos cargar las estadísticas. Intenta nuevamente.';

        if (error.status === 403) {
            message = 'No tienes permiso para consultar esta estadística.';
        } else if (error.status === 422) {
            const errors = error.payload?.errors ?? {};
            message = Object.values(errors).flat()[0] ?? 'Revisa los filtros seleccionados.';
        }

        elements.errorMessage.textContent = message;
        elements.error.classList.remove('hidden');
        elements.empty.classList.add('hidden');
        elements.content.classList.add('hidden');
    }

    function renderStatistics(data) {
        destroyChart();
        elements.error.classList.add('hidden');
        elements.panelTitle.textContent = PANEL_TITLES[data.indicator] ?? data.label;
        elements.panelDescription.textContent = data.description;
        elements.periodLabel.textContent = `${periodDisplay(data)} · ${data.scope_label}`;

        if (data.empty) {
            elements.content.classList.add('hidden');
            elements.empty.classList.remove('hidden');
            return;
        }

        elements.empty.classList.add('hidden');
        elements.content.classList.remove('hidden');
        elements.summaryCurrent.textContent = summaryText(data);
        renderVariation(data.summary);
        renderInsights(data);
        renderChart(data);
    }

    function periodDisplay(data) {
        if (data.period.key === 'custom') {
            return formatDateRange(data.period.start, data.period.end);
        }

        return elements.period.selectedOptions[0]?.textContent.trim() ?? data.period.label;
    }

    function summaryText(data) {
        const period = periodDisplay(data).toLocaleLowerCase('es-EC');
        if (data.indicator === 'income') {
            return `${currencyFormatter.format(Number(data.summary.current))} ${period}`;
        }

        const unit = SUMMARY_UNITS[data.indicator] ?? data.label.toLocaleLowerCase('es-EC');
        return `${numberFormatter.format(Number(data.summary.current))} ${unit} ${period}`;
    }

    function renderVariation(summary) {
        const classes = variationClasses(summary);
        elements.summaryVariation.className = `inline-flex w-fit items-center gap-2 rounded-full px-3 py-1.5 text-sm font-semibold ${classes}`;
        elements.trendIcon.textContent = summary.trend === 'up' ? '↑' : summary.trend === 'down' ? '↓' : '—';
        elements.variationLabel.textContent = summary.label;
    }

    function variationClasses(summary) {
        if (summary.trend === 'flat') return 'bg-slate-100 text-slate-600';
        if (summary.polarity === 'informational') return 'bg-[#EFF6FF] text-[#1D4ED8]';

        const favorable = summary.polarity === 'higher_is_better'
            ? summary.trend === 'up'
            : summary.trend === 'down';

        return favorable
            ? 'bg-[#ECFDF5] text-[#047857]'
            : 'bg-[#FEF2F2] text-[#B91C1C]';
    }

    function renderInsights(data) {
        elements.insights.textContent = '';

        data.insights.slice(0, 4).forEach((insight) => {
            const article = document.createElement('article');
            article.className = 'rounded-lg border border-[#E2E8F0] bg-[#F8FAFC] p-4';

            const label = document.createElement('p');
            label.className = 'text-xs font-semibold uppercase tracking-wide text-[#64748B]';
            label.textContent = insight.label;

            const value = document.createElement('p');
            value.className = 'mt-2 break-words text-xl font-bold text-[#0F172A]';
            value.textContent = formatInsight(insight, data.indicator);

            article.append(label, value);
            elements.insights.append(article);
        });
    }

    function formatInsight(insight, indicator) {
        if (insight.value === null || insight.value === '') return 'Sin datos';
        if (typeof insight.value !== 'number') return String(insight.value);
        if (MONEY_INSIGHTS.has(insight.key) || (indicator === 'income' && insight.key === 'daily_average')) {
            return currencyFormatter.format(insight.value);
        }
        if (PERCENT_INSIGHTS.has(insight.key)) {
            return `${numberFormatter.format(insight.value)} %`;
        }

        return numberFormatter.format(insight.value);
    }

    function renderChart(data) {
        const labels = data.series.map((point) => formatSeriesLabel(point.label));
        const values = data.series.map((point) => Number(point.value));
        const doughnut = data.chart_type === 'doughnut';

        elements.canvas.setAttribute(
            'aria-label',
            `Gráfica de ${data.label.toLocaleLowerCase('es-EC')} para ${periodDisplay(data).toLocaleLowerCase('es-EC')}`,
        );

        const dataset = {
            label: data.label,
            data: values,
            borderColor: '#2563EB',
            backgroundColor: doughnut
                ? values.map((_, index) => DOUGHNUT_COLORS[index % DOUGHNUT_COLORS.length])
                : data.chart_type === 'line' ? 'rgba(37, 99, 235, 0.12)' : 'rgba(37, 99, 235, 0.82)',
            borderWidth: doughnut ? 0 : 2,
            borderRadius: data.chart_type === 'bar' ? 6 : 0,
            pointBackgroundColor: '#2563EB',
            pointBorderColor: '#FFFFFF',
            pointBorderWidth: 2,
            pointRadius: data.chart_type === 'line' ? 3 : 0,
            pointHoverRadius: data.chart_type === 'line' ? 5 : 0,
            tension: data.chart_type === 'line' ? 0.3 : 0,
            fill: data.chart_type === 'line',
        };

        chart = new Chart(elements.canvas, {
            type: data.chart_type,
            data: { labels, datasets: [dataset] },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: { duration: 300 },
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: {
                        display: doughnut,
                        position: 'bottom',
                        labels: { color: '#475569', usePointStyle: true, padding: 18 },
                    },
                    tooltip: {
                        callbacks: {
                            label(context) {
                                const value = Number(context.raw);
                                const formatted = data.indicator === 'income'
                                    ? currencyFormatter.format(value)
                                    : numberFormatter.format(value);
                                return ` ${context.label}: ${formatted}`;
                            },
                        },
                    },
                },
                scales: doughnut ? {} : {
                    x: {
                        grid: { display: false },
                        ticks: { color: '#64748B', maxRotation: 0, autoSkipPadding: 18 },
                        border: { display: false },
                    },
                    y: {
                        beginAtZero: true,
                        grid: { color: 'rgba(148, 163, 184, 0.18)' },
                        ticks: {
                            color: '#64748B',
                            precision: data.indicator === 'income' ? undefined : 0,
                            callback(value) {
                                return data.indicator === 'income'
                                    ? currencyFormatter.format(Number(value))
                                    : numberFormatter.format(Number(value));
                            },
                        },
                        border: { display: false },
                    },
                },
            },
        });
    }

    function formatSeriesLabel(label) {
        if (/^\d{4}-\d{2}-\d{2}$/.test(label)) return dateFormatter.format(new Date(`${label}T12:00:00`));
        if (/^\d{4}-\d{2}$/.test(label)) {
            const [year, month] = label.split('-').map(Number);
            return new Intl.DateTimeFormat('es-EC', { month: 'short', year: 'numeric' })
                .format(new Date(year, month - 1, 1));
        }
        return label;
    }

    function formatDateRange(start, end) {
        return `${dateFormatter.format(new Date(`${start}T12:00:00`))} – ${dateFormatter.format(new Date(`${end}T12:00:00`))}`;
    }

    function destroyChart() {
        chart?.destroy();
        chart = null;
    }
}
