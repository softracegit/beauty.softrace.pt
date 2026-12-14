@extends('partials.layouts.main')
@section('title', 'Dashboard - Clientes | Beauty CRM')

@section('css')
@include('dashboard.partials.dm-styles')
<style>
    .dc-split { display: flex; height: 10px; border-radius: 6px; overflow: hidden; background: var(--border-color, #eef0f4); }
    .dc-split > span { display: block; height: 100%; }
    .dc-legend { display: flex; flex-wrap: wrap; gap: 6px 16px; font-size: .8125rem; color: var(--muted-color); }
    .dc-legend i { display: inline-block; width: 9px; height: 9px; border-radius: 50%; margin-right: 6px; }
    .dc-big { font-size: 2rem; font-weight: 700; line-height: 1.1; font-variant-numeric: tabular-nums; }
    .dc-stat + .dc-stat { border-top: 1px solid var(--border-color, rgba(0,0,0,.06)); padding-top: 1rem; margin-top: 1rem; }
</style>
@endsection

@section('content')

@if (session('success'))
    <div class="alert alert-success alert-dismissible fade show" role="alert">
        {{ session('success') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
@endif

@include('dashboard.partials.period-filter', [
    'title' => 'Clientes',
    'action' => route('dashboard.clientes'),
    'formId' => 'dash-clientes-filters',
])

@php
    $k = $cli['kpis'];
    $v = $cli['variacao'];
    $num = fn ($n) => number_format((float) $n, 0, ',', ' ');
    $eur = fn ($n) => number_format((float) $n, 0, ',', ' ').' €';
    $trend = function ($value) use ($cli) {
        if ($value === null) {
            return '';
        }
        $cls = $value > 0 ? 'up' : ($value < 0 ? 'down' : '');

        return '<span class="dm-trend '.$cls.'" title="vs '.e($cli['comparacao']).'">'.($value > 0 ? '+' : '').number_format($value, 1, ',', ' ').'%</span>';
    };
    $split = $cli['marcacoes_split'];
    $splitTotal = $split['novos'] + $split['recorrentes'];
    $pctNovosMarc = $splitTotal > 0 ? round($split['novos'] / $splitTotal * 100) : 0;
    $groupingLabels = ['dia' => 'Por dia', 'semana' => 'Por semana', 'mes' => 'Por mês'];
    // Indicadores clicáveis → offcanvas com a lista de clientes (DashboardDrilldownService).
    $ddKpi = fn (string $metric, string $title, int $n) => $n > 0
        ? 'role="button" tabindex="0" aria-label="Ver lista: '.e($title).'" '.\App\Services\Dashboard\DashboardDrilldownService::attrs($metric, $period['start'], $period['end'], $title.' · '.$period['label'])
        : '';
@endphp

{{-- Indicadores do período --}}
<div class="dm-kpis">
    <div class="dash-kpi" {!! $ddKpi('clientes_atendidos', 'Clientes atendidos', (int) $k['atendidos']) !!}>
        <div class="dash-kpi-icon primary"><i class="ph-duotone ph-users-three"></i></div>
        <div class="dash-kpi-body">
            <div class="dash-kpi-value">{{ $num($k['atendidos']) }} {!! $trend($v['atendidos']) !!}</div>
            <div class="dash-kpi-label">Clientes atendidos</div>
            <div class="dm-kpi-sub">{{ $num($k['marcacoes']) }} marcações · {{ $period['label'] }}</div>
        </div>
    </div>
    <div class="dash-kpi" {!! $ddKpi('clientes_novos', 'Clientes novos', (int) $k['novos']) !!}>
        <div class="dash-kpi-icon info"><i class="ph-duotone ph-sparkle"></i></div>
        <div class="dash-kpi-body">
            <div class="dash-kpi-value">{{ $num($k['novos']) }} {!! $trend($v['novos']) !!}</div>
            <div class="dash-kpi-label">Clientes novos</div>
            <div class="dm-kpi-sub">1.ª marcação no período</div>
        </div>
    </div>
    <div class="dash-kpi" {!! $ddKpi('clientes_recorrentes', 'Clientes recorrentes', (int) $k['recorrentes']) !!}>
        <div class="dash-kpi-icon success"><i class="ph-duotone ph-repeat"></i></div>
        <div class="dash-kpi-body">
            <div class="dash-kpi-value">{{ $k['pct_recorrentes'] !== null ? $k['pct_recorrentes'].'%' : '—' }}</div>
            <div class="dash-kpi-label">Recorrentes</div>
            <div class="dm-kpi-sub">{{ $num($k['recorrentes']) }} já tinham vindo antes</div>
        </div>
    </div>
    <div class="dash-kpi" {!! $ddKpi('clientes_registados', 'Clientes registados', (int) $k['registados']) !!}>
        <div class="dash-kpi-icon warning"><i class="ph-duotone ph-user-plus"></i></div>
        <div class="dash-kpi-body">
            <div class="dash-kpi-value">{{ $num($k['registados']) }} {!! $trend($v['registados']) !!}</div>
            <div class="dash-kpi-label">Registados</div>
            <div class="dm-kpi-sub">{{ $num($k['total_clientes']) }} clientes no total</div>
        </div>
    </div>
</div>

@include('dashboard.partials.retencao-card', ['retencao' => $retencao, 'canExport' => true])

{{-- Créditos dos clientes (quem tem e quem já teve; reembolso em € só para o admin) --}}
@include('dashboard.partials.creditos-card')

{{-- Faltas e pré-pagamento (situação de hoje + quem já passou por isso; histórico por cliente no modal) --}}
@include('dashboard.partials.faltas-card')
@include('clientes.partials.faltas-historico-modal')

{{-- Evolução + novos vs recorrentes --}}
<div class="dash-grid dash-grid-charts mb-4">
    <div class="card dash-chart-main">
        <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
            <h5 class="card-title mb-0">Evolução</h5>
            <div class="d-flex flex-wrap align-items-center gap-2 dm-series-tools">
                <select class="form-select form-select-sm w-auto" form="dash-clientes-filters" name="agrupar" aria-label="Agrupar"
                    onchange="this.form.requestSubmit ? this.form.requestSubmit() : this.form.submit()">
                    <option value="" @selected($groupingRequested === 'auto')>Automático ({{ mb_strtolower($groupingLabels[$grouping]) }})</option>
                    @foreach ($groupingLabels as $gKey => $gLabel)
                        <option value="{{ $gKey }}" @selected($groupingRequested === $gKey)>{{ $gLabel }}</option>
                    @endforeach
                </select>
            </div>
        </div>
        <div class="card-body">
            <div id="dcEvolucaoChart" class="dd-chart" style="min-height: 320px"></div>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <h5 class="card-title mb-0">Novos vs recorrentes</h5>
        </div>
        <div class="card-body">
            <div class="dc-stat">
                <div class="small text-muted mb-2">Marcações no período</div>
                <div class="dc-split mb-2" title="{{ $pctNovosMarc }}% de clientes novos">
                    <span style="width: {{ $pctNovosMarc }}%; background: var(--info-color, #0ea5e9)"></span>
                    <span style="width: {{ $splitTotal > 0 ? 100 - $pctNovosMarc : 0 }}%; background: var(--success-color, #10b981)"></span>
                </div>
                <div class="dc-legend">
                    <span><i style="background: var(--info-color, #0ea5e9)"></i><strong class="text-body">{{ $num($split['novos']) }}</strong> de clientes novos</span>
                    <span><i style="background: var(--success-color, #10b981)"></i><strong class="text-body">{{ $num($split['recorrentes']) }}</strong> de recorrentes</span>
                </div>
            </div>
            <div class="dc-stat">
                <div class="small text-muted mb-1">Intervalo médio entre visitas</div>
                @if ($k['intervalo_medio'] !== null)
                    <div class="dc-big">{{ $num($k['intervalo_medio']) }} <span class="fs-6 fw-normal text-muted">dias</span></div>
                    <div class="small text-muted">desde a visita anterior, nas visitas do período</div>
                @else
                    <div class="text-muted small">Ainda sem regressos no período.</div>
                @endif
            </div>
            <div class="dc-stat">
                <div class="small text-muted mb-1">Visitas por cliente</div>
                <div class="dc-big">{{ $k['visitas_por_cliente'] !== null ? number_format($k['visitas_por_cliente'], 1, ',', ' ') : '—' }}</div>
                <div class="small text-muted">média de marcações por cliente atendido</div>
            </div>
        </div>
    </div>
</div>

{{-- Melhores clientes no período --}}
<div class="dm-grid-2 mb-4">
    <div class="card mb-0">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h5 class="card-title mb-0">Mais marcações</h5>
            <a href="{{ route('clientes.index') }}" class="btn btn-sm btn-outline-primary">Ver todos</a>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table dash-table dm-table mb-0">
                    <thead><tr><th>Cliente</th><th class="text-end">Marcações</th><th class="text-end">Receita</th></tr></thead>
                    <tbody>
                        @forelse ($cli['top_marcacoes'] as $row)
                            <tr>
                                <td><a href="{{ route('clientes.show', $row->client) }}" class="fw-medium">{{ $row->client->name }}</a></td>
                                <td class="text-end">{{ $num($row->marcacoes) }}</td>
                                <td class="text-end">{{ $row->receita > 0 ? $eur($row->receita) : '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="dm-empty">Sem marcações no período.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="card mb-0">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h5 class="card-title mb-0">Mais receita</h5>
            <a href="{{ route('clientes.index') }}" class="btn btn-sm btn-outline-primary">Ver todos</a>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table dash-table dm-table mb-0">
                    <thead><tr><th>Cliente</th><th class="text-end">Receita</th><th class="text-end">Marcações</th></tr></thead>
                    <tbody>
                        @forelse ($cli['top_receita'] as $row)
                            <tr>
                                <td><a href="{{ route('clientes.show', $row->client) }}" class="fw-medium">{{ $row->client->name }}</a></td>
                                <td class="text-end fw-semibold">{{ $eur($row->receita) }}</td>
                                <td class="text-end">{{ $num($row->marcacoes) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="dm-empty">Sem receita de marcações concluídas no período.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

{{-- Registados no período --}}
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="card-title mb-0">Registados · {{ $period['label'] }}</h5>
        <a href="{{ route('clientes.index') }}" class="btn btn-sm btn-outline-primary">Ver todos</a>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table dash-table dm-table mb-0">
                <thead><tr><th>Nome</th><th>Email</th><th>Telefone</th><th class="text-end">Registo</th></tr></thead>
                <tbody>
                    @forelse ($cli['registados_lista'] as $client)
                        <tr>
                            <td><a href="{{ route('clientes.show', $client) }}" class="fw-medium">{{ $client->name }}</a></td>
                            <td>{{ $client->email ?: '—' }}</td>
                            <td class="text-nowrap">{{ $client->phone ?: '—' }}</td>
                            <td class="text-end text-nowrap">{{ $client->created_at?->timezone($period['start']->getTimezone())->format('d/m/Y') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="dm-empty">Nenhum cliente registado no período.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

@include('dashboard.partials.drilldown-offcanvas')
@include('dashboard.partials.retencao-script')
@endsection

@section('js')
<script>
document.addEventListener('DOMContentLoaded', function () {
    var css = getComputedStyle(document.documentElement);
    var color = function (name, fallback) { return (css.getPropertyValue(name) || '').trim() || fallback; };
    var muted = color('--muted-color', '#6b7280');
    var border = color('--border-color', '#e5e7eb');
    var series = @json($cli['series']);
    var el = document.querySelector('#dcEvolucaoChart');
    if (!el || !window.ApexCharts) return;
    var chartOpts = {
        series: [
            { name: 'Atendidos', type: 'column', data: series.atendidos },
            { name: 'Novos', type: 'line', data: series.novos },
            { name: 'Registados', type: 'line', data: series.registados }
        ],
        chart: { height: 320, fontFamily: 'inherit', toolbar: { show: false } },
        plotOptions: { bar: { borderRadius: 4, columnWidth: series.categories.length > 40 ? '80%' : '55%' } },
        colors: [color('--accent-color', '#6366f1'), color('--info-color', '#0ea5e9'), color('--warning-color', '#f59e0b')],
        stroke: { width: [0, 3, 2], dashArray: [0, 0, 5], curve: 'smooth' },
        markers: { size: series.categories.length > 31 ? 0 : 3 },
        dataLabels: { enabled: false },
        legend: { position: 'top', horizontalAlign: 'right', fontSize: '12px' },
        xaxis: {
            categories: series.categories,
            axisBorder: { show: false },
            axisTicks: { show: false },
            labels: { rotate: -45, hideOverlappingLabels: true, style: { colors: muted, fontSize: '11px' } },
            tickAmount: window.innerWidth < 600 ? Math.min(6, series.categories.length) : (series.categories.length > 31 ? 16 : undefined)
        },
        yaxis: { min: 0, forceNiceScale: true, labels: { style: { colors: muted, fontSize: '12px' }, formatter: function (v) { return Math.round(v); } } },
        grid: { borderColor: border, strokeDashArray: 4, xaxis: { lines: { show: false } } },
        tooltip: { shared: true, intersect: false },
        states: { active: { filter: { type: 'none' } } }
    };
    // Clique: coluna → clientes atendidos nessa barra; ponto da linha → novos / registados (mesma conta do gráfico).
    if (typeof window.dashDrillChartEvents === 'function') {
        var ddMetric = ['clientes_atendidos', 'clientes_novos', 'clientes_registados'];
        var ddName = ['Clientes atendidos', 'Clientes novos', 'Clientes registados'];
        var ddData = [series.atendidos, series.novos, series.registados];
        var fmtDay = function (d) { return d.split('-').reverse().join('/'); };
        chartOpts.chart.events = window.dashDrillChartEvents(function (s, i) {
            var r = series.ranges[i];
            if (s < 0 || s > 2 || !r || !ddData[s][i]) return;
            window.dashDrillOpen({ metrica: ddMetric[s], desde: r[0], ate: r[1] },
                ddName[s] + ' · ' + (r[0] === r[1] ? fmtDay(r[0]) : fmtDay(r[0]) + ' – ' + fmtDay(r[1])));
        });
    }
    new ApexCharts(el, chartOpts).render();
});
</script>
@endsection
