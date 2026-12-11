<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Estadísticas - {{ $statistics['label'] }}</title>
    <style>
        @page { size: A4 landscape; margin: 10mm 9mm; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #ffffff; color: #0f172a; font-family: DejaVu Sans, Arial, sans-serif; font-size: 12px; }
        .actions { margin: 16px auto; max-width: 1120px; text-align: right; }
        .actions button { border: 0; border-radius: 8px; background: #2563eb; color: #fff; cursor: pointer; font-weight: 700; padding: 10px 18px; }
        .document { margin: 0 auto 18px; max-width: 1120px; background: #fff; padding: 26px 30px 20px; }
        .header { border-bottom: 2px solid #dbeafe; padding-bottom: 14px; }
        .header-table, .summary-table, .insights-table { width: 100%; border-collapse: collapse; }
        .brand-cell { width: 52%; vertical-align: middle; }
        .meta-cell { width: 48%; text-align: right; vertical-align: top; }
        .clinic-logo { display: inline-block; max-height: 58px; max-width: 220px; vertical-align: middle; }
        .clinic-name { margin: 7px 0 0; color: #0f172a; font-size: 20px; font-weight: 700; }
        .report-title { margin: 3px 0 8px; color: #2563eb; font-size: 19px; font-weight: 700; }
        .meta-line { margin: 3px 0; color: #475569; }
        .summary-table { margin-top: 17px; }
        .summary-card, .comparison-card { border: 1px solid #e2e8f0; border-radius: 10px; background: #f8fafc; padding: 13px 16px; vertical-align: middle; }
        .summary-card { width: 58%; }
        .comparison-card { width: 40%; text-align: right; }
        .card-gap { width: 2%; }
        .eyebrow { color: #64748b; font-size: 10px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; }
        .summary-value { margin-top: 4px; color: #0f172a; font-size: 28px; font-weight: 700; }
        .summary-label { color: #475569; font-size: 13px; }
        .comparison-value { color: #2563eb; font-size: 17px; font-weight: 700; }

        .chart { height: 240px; margin-top: 12px; overflow: hidden; }
        .chart svg, .chart img { display: block; height: 240px; width: 100%; }
        .pdf-document { padding: 16px 24px 10px; }
        .pdf-document .header { padding-bottom: 9px; }
        .pdf-document .summary-table { margin-top: 10px; }
        .pdf-document .summary-card, .pdf-document .comparison-card { padding: 9px 12px; }
        .pdf-document .summary-value { font-size: 24px; }
        .pdf-document .chart { height: auto; margin-top: 10px; overflow: visible; }
        .pdf-document .chart img { height: auto; margin: 0 auto; max-width: 100%; width: 800px; }
        .pdf-document .insights { margin-top: 10px; }
        .pdf-document .footer { margin-top: 10px; }
        .empty { margin-top: 20px; border: 1px dashed #cbd5e1; border-radius: 10px; background: #f8fafc; color: #475569; padding: 62px 24px; text-align: center; }
        .empty strong { display: block; margin-bottom: 6px; color: #0f172a; font-size: 16px; }
        .insights { margin-top: 15px; }
        .insights-title { margin: 0 0 7px; color: #334155; font-size: 12px; font-weight: 700; }
        .insights-table { table-layout: fixed; }
        .insight { border: 1px solid #e2e8f0; background: #fff; padding: 9px 10px; vertical-align: top; }
        .insight-gap { width: 1.3%; }
        .insight-label { color: #64748b; font-size: 10px; }
        .insight-value { margin-top: 4px; color: #0f172a; font-size: 14px; font-weight: 700; }
        .footer { margin-top: 16px; border-top: 1px solid #e2e8f0; color: #64748b; font-size: 9px; padding-top: 9px; text-align: center; }
        @media print {
            body { background: #fff; }
            .actions { display: none !important; }
            .document { margin: 0; max-width: none; min-height: 0; padding: 0; }
            .footer { position: fixed; right: 0; bottom: -4mm; left: 0; margin-top: 0; }
        }
    </style>
</head>
<body>
    @unless ($forPdf)
        <div class="actions">
            <button type="button" onclick="window.print()">Imprimir</button>
        </div>
    @endunless

    <main class="document{{ $forPdf ? ' pdf-document' : '' }}">
        <header class="header">
            <table class="header-table" role="presentation">
                <tr>
                    <td class="brand-cell">
                        @if ($logoSrc)
                            <img src="{{ $logoSrc }}" alt="Logo de {{ $clinic->name }}" class="clinic-logo">
                        @endif
                        <div class="clinic-name">{{ $clinic->name }}</div>
                    </td>
                    <td class="meta-cell">
                        <div class="report-title">Estadísticas - {{ $statistics['label'] }}</div>
                        <div class="meta-line"><strong>Periodo:</strong> {{ $periodLabel }}</div>
                        <div class="meta-line"><strong>Generado:</strong> {{ $generatedAt->format('d/m/Y H:i') }} ({{ $timezone }})</div>
                        <div class="meta-line"><strong>Generado por:</strong> {{ $generatedBy->name }}</div>
                    </td>
                </tr>
            </table>
        </header>

        <table class="summary-table" role="presentation">
            <tr>
                <td class="summary-card">
                    <div class="eyebrow">Resumen del periodo</div>
                    <div class="summary-value">{{ $summaryValue }}</div>
                    <div class="summary-label">{{ $statistics['label'] }}</div>
                </td>
                <td class="card-gap"></td>
                <td class="comparison-card">
                    <div class="eyebrow">Comparación</div>
                    <div class="comparison-value">{{ $comparisonSymbol }} {{ $statistics['summary']['label'] }}</div>

                </td>
            </tr>
        </table>

        @if ($statistics['empty'])
            <section class="empty">
                <strong>{{ $statistics['empty_message'] }}</strong>
                <span>Prueba seleccionando otro periodo.</span>
            </section>
        @else
            <section class="chart" aria-label="Gráfica de {{ $statistics['label'] }}">
                @if ($forPdf)
                    <img src="{{ $chartImageSrc }}" alt="Gráfica de {{ $statistics['label'] }}">
                @else
                    {!! $chartSvg !!}
                @endif
            </section>

            @if ($formattedInsights !== [])
                <section class="insights">
                    <h2 class="insights-title">Datos destacados</h2>
                    <table class="insights-table" role="presentation">
                        <tr>
                            @foreach ($formattedInsights as $insight)
                                <td class="insight">
                                    <div class="insight-label">{{ $insight['label'] }}</div>
                                    <div class="insight-value">{{ $insight['value'] }}</div>
                                </td>
                                @unless ($loop->last)
                                    <td class="insight-gap"></td>
                                @endunless
                            @endforeach
                        </tr>
                    </table>
                </section>
            @endif
        @endif

        <footer class="footer">Generado de forma segura por MediFlow</footer>
    </main>
</body>
</html>
