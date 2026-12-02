@extends('partials.layouts.main')
@section('title', 'Dashboard - Financeiro | Beauty CRM')

@section('css')
@include('dashboard.partials.dm-styles')
<style>
    .df-strip {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: var(--spacing-lg);
        margin-bottom: var(--spacing-lg);
    }
    @media (max-width: 767px) {
        .df-strip { grid-template-columns: minmax(0, 1fr); gap: var(--spacing-sm); }
    }
    .df-bars { display: flex; flex-direction: column; gap: 0.7rem; }
    .df-bar-row { font-size: 0.8125rem; }
    .df-bar-row .top {
        display: flex;
        justify-content: space-between;
        gap: 0.5rem;
        margin-bottom: 0.25rem;
    }
    .df-bar-row .top strong { font-variant-numeric: tabular-nums; white-space: nowrap; }
    .df-bar-row .bar {
        height: 0.5rem;
        border-radius: 999px;
        background: var(--background-color);
        overflow: hidden;
    }
    .df-bar-row .bar span {
        display: block;
        height: 100%;
        border-radius: 999px;
        background: var(--accent-color, #4f6bed);
    }
    .df-pend {
        display: flex;
        flex-direction: column;
        gap: 1rem;
    }
    .df-pend .value {
        font-size: 1.3rem;
        font-weight: 700;
        color: var(--heading-color);
    }
    .df-pend .label { font-size: 0.8125rem; color: var(--muted-color); }
    .df-team-total td { font-weight: 600; background: var(--background-color); }
</style>
@endsection

@section('content')
@php
    $k = $fin['kpis'];
    $eur = fn ($v, int $dec = 0) => number_format((float) $v, $dec, ',', ' ').' €';
    $num = fn ($n) => number_format((float) $n, 0, ',', ' ');
    $variacao = $fin['variacao'];
@endphp

@include('dashboard.partials.period-filter', [
    'title' => 'Financeiro',
    'action' => route('dashboard.financeiro'),
    'formId' => 'dash-financeiro-filters',
])

{{-- Sempre visível: hoje, esta semana e este mês (no estilo dos indicadores) --}}
@php $stripIcons = ['hoje' => ['success', 'ph-calendar-check'], 'semana' => ['primary', 'ph-calendar-dots'], 'mes' => ['info', 'ph-calendar-blank']]; @endphp
<div class="df-strip">
    @foreach ($fin['resumo'] as $key => $r)
        <div class="dash-kpi">
            <div class="dash-kpi-icon {{ $stripIcons[$key][0] }}"><i class="ph-duotone {{ $stripIcons[$key][1] }}"></i></div>
            <div class="dash-kpi-body">
                <div class="dash-kpi-value">
                    {{ $eur($r['faturado']) }}
                    @if ($r['variacao'] !== null)
                        <span class="dm-trend {{ $r['variacao'] > 0 ? 'up' : ($r['variacao'] < 0 ? 'down' : '') }}" title="vs {{ $r['comparacao'] }}">{{ $r['variacao'] > 0 ? '+' : '' }}{{ number_format($r['variacao'], 1, ',', ' ') }}%</span>
                    @endif
                </div>
                <div class="dash-kpi-label">{{ $r['label'] }}</div>
                <div class="dm-kpi-sub">Previsto {{ $eur($r['previsto']) }}</div>
            </div>
        </div>
    @endforeach
</div>

{{-- Indicadores do período --}}
<div class="dm-kpis">
    <div class="dash-kpi">
        <div class="dash-kpi-icon primary"><i class="ph-duotone ph-currency-eur"></i></div>
        <div class="dash-kpi-body">
            <div class="dash-kpi-value">
                {{ $eur($k['faturado']) }}
                @if ($variacao !== null)
                    <span class="dm-trend {{ $variacao > 0 ? 'up' : ($variacao < 0 ? 'down' : '') }}" title="vs {{ $fin['comparacao'] }}">{{ $variacao > 0 ? '+' : '' }}{{ number_format($variacao, 1, ',', ' ') }}%</span>
                @endif
            </div>
            <div class="dash-kpi-label">Faturado</div>
            <div class="dm-kpi-sub">{{ $num($k['num_faturas']) }} faturas pagas · {{ $period['label'] }}</div>
        </div>
    </div>
    <div class="dash-kpi">
        <div class="dash-kpi-icon info"><i class="ph-duotone ph-calendar-dots"></i></div>
        <div class="dash-kpi-body">
            <div class="dash-kpi-value">{{ $eur($k['previsto']) }}</div>
            <div class="dash-kpi-label">Total previsto</div>
            <div class="dm-kpi-sub">{{ $eur($k['por_faturar']) }} ainda por faturar</div>
        </div>
    </div>
    <div class="dash-kpi">
        <div class="dash-kpi-icon success"><i class="ph-duotone ph-scales"></i></div>
        <div class="dash-kpi-body">
            <div class="dash-kpi-value">{{ $k['ticket_medio'] !== null ? $eur($k['ticket_medio'], 2) : '—' }}</div>
            <div class="dash-kpi-label">Ticket médio</div>
            <div class="dm-kpi-sub">por fatura paga</div>
        </div>
    </div>
    <div class="dash-kpi">
        <div class="dash-kpi-icon warning"><i class="ph-duotone ph-users-three"></i></div>
        <div class="dash-kpi-body">
            <div class="dash-kpi-value">{{ $num($k['clientes']) }}</div>
            <div class="dash-kpi-label">Clientes que pagaram</div>
            <div class="dm-kpi-sub">{{ $k['descontos'] > 0 ? $eur($k['descontos']).' em descontos' : 'sem descontos' }}</div>
        </div>
    </div>
</div>

{{-- Receita ao longo do tempo --}}
@php $groupingLabels = ['dia' => 'Por dia', 'semana' => 'Por semana', 'mes' => 'Por mês']; @endphp
<div class="card mb-4">
    <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
        <h5 class="card-title mb-0">Receita</h5>
        <div class="d-flex flex-wrap align-items-center gap-2 dm-series-tools">
            <select class="form-select form-select-sm w-auto" form="dash-financeiro-filters" name="agrupar" aria-label="Agrupar"
                onchange="this.form.requestSubmit ? this.form.requestSubmit() : this.form.submit()">
                <option value="" @selected($groupingRequested === 'auto')>Automático ({{ mb_strtolower($groupingLabels[$grouping]) }})</option>
                @foreach ($groupingLabels as $gKey => $gLabel)
                    <option value="{{ $gKey }}" @selected($groupingRequested === $gKey)>{{ $gLabel }}</option>
                @endforeach
            </select>
        </div>
    </div>
    <div class="card-body">
        <div id="dfReceitaChart" style="min-height: 320px;"></div>
        <div class="dm-kpi-sub mt-1">Barras: faturado (pago) e o que está por faturar das marcações do período. Linha: faturado no período anterior.</div>
    </div>
</div>

{{-- Métodos, categorias, pendentes --}}
@php $pend = $fin['pendentes']; @endphp
<div class="dm-grid-3" style="align-items: start;">
    <div class="card mb-0">
        <div class="card-header"><h5 class="card-title mb-0">Métodos de pagamento</h5></div>
        <div class="card-body">
            @if (count($fin['metodos']) > 0)
                <div id="dfMetodosChart"></div>
                <div class="df-bars mt-2">
                    @foreach ($fin['metodos'] as $m)
                        <div class="df-bar-row">
                            <div class="top">
                                <span>{{ $m['nome'] }} <span class="muted">· {{ $num($m['qtd']) }}×</span></span>
                                <strong>{{ $eur($m['valor']) }} <span class="muted fw-normal">· {{ number_format($m['pct'], 0) }}%</span></strong>
                            </div>
                        </div>
                    @endforeach
                </div>
            @else
                <div class="dm-empty">Sem vendas neste período.</div>
            @endif
        </div>
    </div>

    <div class="card mb-0">
        <div class="card-header"><h5 class="card-title mb-0">Por categoria</h5></div>
        <div class="card-body">
            @if (count($fin['categorias']) > 0)
                <div class="df-bars">
                    @foreach ($fin['categorias'] as $c)
                        <div class="df-bar-row">
                            <div class="top"><span>{{ $c['categoria'] }}</span><strong>{{ $eur($c['receita']) }} <span class="muted fw-normal">· {{ number_format($c['pct'], 0) }}%</span></strong></div>
                            <div class="bar"><span style="width: {{ max(2, $c['pct']) }}%"></span></div>
                        </div>
                    @endforeach
                </div>
            @else
                <div class="dm-empty">Sem vendas neste período.</div>
            @endif
        </div>
    </div>

    <div class="card mb-0">
        <div class="card-header"><h5 class="card-title mb-0">Pendentes</h5></div>
        <div class="card-body">
            <div class="df-pend">
                <div>
                    <div class="value">{{ $eur($pend['passadas_valor'], 2) }}</div>
                    <div class="label">Por receber de {{ $num($pend['passadas_qtd']) }} {{ $pend['passadas_qtd'] === 1 ? 'marcação já feita' : 'marcações já feitas' }}</div>
                </div>
                <div>
                    <div class="value">{{ $eur($pend['sinais_valor'], 2) }}</div>
                    <div class="label">Sinais já recebidos de {{ $num($pend['sinais_qtd']) }} {{ $pend['sinais_qtd'] === 1 ? 'marcação futura' : 'marcações futuras' }}</div>
                </div>
            </div>
        </div>
    </div>
</div>

{{-- Serviços + clientes --}}
<div class="dm-grid-2">
    <div class="card mb-0">
        <div class="card-header"><h5 class="card-title mb-0">Serviços que mais faturaram</h5></div>
        <div class="card-body p-0">
            @if (count($fin['servicos']) > 0)
                <div class="table-responsive">
                    <table class="table dm-table">
                        <thead>
                            <tr>
                                <th>Serviço</th>
                                <th class="num">Vezes</th>
                                <th class="num">Preço médio</th>
                                <th class="num">Receita</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($fin['servicos'] as $s)
                                <tr>
                                    <td>
                                        {{ $s['servico'] }}
                                        @if ($s['categoria'])<div class="muted small">{{ $s['categoria'] }}</div>@endif
                                    </td>
                                    <td class="num">{{ $num($s['qtd']) }}</td>
                                    <td class="num muted">{{ $s['preco_medio'] !== null ? $eur($s['preco_medio'], 2) : '—' }}</td>
                                    <td class="num">{{ $eur($s['receita']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="dm-empty">Sem vendas neste período.</div>
            @endif
        </div>
    </div>

    <div class="card mb-0">
        <div class="card-header"><h5 class="card-title mb-0">Melhores clientes</h5></div>
        <div class="card-body p-0">
            @if (count($fin['clientes_top']) > 0)
                <div class="table-responsive">
                    <table class="table dm-table">
                        <thead>
                            <tr>
                                <th>Cliente</th>
                                <th class="num">Visitas</th>
                                <th class="num">Gastou</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($fin['clientes_top'] as $c)
                                <tr>
                                    <td><a href="{{ route('clientes.show', $c['client_id']) }}">{{ $c['nome'] }}</a></td>
                                    <td class="num">{{ $num($c['visitas']) }}</td>
                                    <td class="num">{{ $eur($c['valor']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="dm-empty">Sem vendas neste período.</div>
            @endif
        </div>
    </div>
</div>

{{-- Equipa: o cálculo das comissões é pesado, por isso carrega à parte --}}
<div class="card mb-4">
    <div class="card-header"><h5 class="card-title mb-0">Equipa</h5></div>
    <div class="card-body p-0" id="dfEquipa" data-url="{{ route('dashboard.financeiro.equipa').(request()->getQueryString() ? '?'.request()->getQueryString() : '') }}">
        <div class="dm-empty"><span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>A calcular receita e comissões da equipa…</div>
    </div>
</div>
@endsection

@section('js')
<script>
document.addEventListener('DOMContentLoaded', function () {
    var css = getComputedStyle(document.documentElement);
    var color = function (name, fallback) { return (css.getPropertyValue(name) || '').trim() || fallback; };
    var accent = color('--accent-color', '#6366f1');
    var muted = color('--muted-color', '#6b7280');
    var border = color('--border-color', '#e5e7eb');
    var eur = function (v) { return Number(v || 0).toLocaleString('pt-PT', { maximumFractionDigits: 0 }) + ' €'; };

    var series = @json($fin['series']);
    var el = document.querySelector('#dfReceitaChart');
    if (el && window.ApexCharts) {
        new ApexCharts(el, {
            series: [
                { name: 'Faturado', type: 'column', data: series.faturado },
                { name: 'Por faturar', type: 'column', data: series.por_faturar },
                { name: @json($period['prev_short']), type: 'line', data: series.anterior }
            ],
            chart: { height: 320, stacked: true, fontFamily: 'inherit', toolbar: { show: false } },
            plotOptions: { bar: { borderRadius: 4, columnWidth: series.categories.length > 40 ? '80%' : '55%' } },
            colors: [accent, color('--warning-color', '#f59e0b'), muted],
            fill: { opacity: [1, 0.45, 1] },
            stroke: { width: [0, 0, 2], dashArray: [0, 0, 5], curve: 'straight' },
            dataLabels: { enabled: false },
            legend: { position: 'top', horizontalAlign: 'right', fontSize: '12px' },
            xaxis: {
                categories: series.categories,
                axisBorder: { show: false },
                axisTicks: { show: false },
                labels: { rotate: -45, hideOverlappingLabels: true, style: { colors: muted, fontSize: '11px' } },
                tickAmount: window.innerWidth < 600 ? Math.min(6, series.categories.length) : (series.categories.length > 31 ? 16 : undefined)
            },
            yaxis: { min: 0, forceNiceScale: true, labels: { style: { colors: muted, fontSize: '12px' }, formatter: eur } },
            grid: { borderColor: border, strokeDashArray: 4, xaxis: { lines: { show: false } } },
            tooltip: { shared: true, intersect: false, y: { formatter: eur } }
        }).render();
    }

    var equipa = document.getElementById('dfEquipa');
    if (equipa) {
        fetch(equipa.getAttribute('data-url'), { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) throw new Error(r.status); return r.text(); })
            .then(function (html) { equipa.innerHTML = html; })
            .catch(function () { equipa.innerHTML = '<div class="dm-empty">Não foi possível calcular a equipa. Recarrega a página.</div>'; });
    }

    var metodos = @json($fin['metodos']);
    var metEl = document.querySelector('#dfMetodosChart');
    if (metEl && window.ApexCharts && metodos.length) {
        new ApexCharts(metEl, {
            series: metodos.map(function (m) { return m.valor; }),
            labels: metodos.map(function (m) { return m.nome; }),
            colors: [accent, '#e8559a', color('--success-color', '#10b981'), color('--warning-color', '#f59e0b'), '#22d3ee', '#a78bfa', '#94a3b8'],
            chart: { type: 'donut', height: 220, fontFamily: 'inherit' },
            legend: { show: false },
            dataLabels: { enabled: false },
            stroke: { width: 2 },
            tooltip: { y: { formatter: eur } },
            plotOptions: { pie: { donut: { size: '64%', labels: { show: true, total: { show: true, label: 'Total', fontSize: '12px', formatter: function (w) { return eur(w.globals.seriesTotals.reduce(function (a, b) { return a + b; }, 0)); } } } } } }
        }).render();
    }
});
</script>
@endsection
