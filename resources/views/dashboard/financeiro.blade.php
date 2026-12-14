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
<style>
    .rp-grid { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 2fr); gap: 1.5rem; align-items: start; }
    @media (max-width: 767px) { .rp-grid { grid-template-columns: 1fr; gap: 1rem; } }
    .rp-value { font-size: 2rem; font-weight: 700; line-height: 1.1; color: var(--heading-color); font-variant-numeric: tabular-nums; }
    .rp-sub { font-size: .8125rem; color: var(--muted-color); margin-top: .35rem; }
    .rp-note { font-size: .75rem; color: var(--muted-color); margin-top: .25rem; }
    .df-pend-link { margin: -.5rem; padding: .5rem; }
    .rp-row--link { margin: 0 -.6rem; padding: .45rem .6rem; border-radius: 10px; cursor: pointer; transition: background .15s ease; }
    .rp-row--link:hover, .rp-row--link:focus-visible { background: var(--background-color, #f5f6f8); outline: none; }
    .df-prepay-sub { color: #2563eb; }
    .rp-row--link .top > span .muted { text-decoration: underline; text-decoration-style: dotted; text-underline-offset: 3px; }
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
            @if (($k['pre_pagamento'] ?? 0) > 0.009)
                <div class="dm-kpi-sub df-prepay-sub" title="Pré-pagamentos de marcações que ainda não foram concluídas">inclui {{ $eur($k['pre_pagamento']) }} de pré-pagamentos</div>
            @endif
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

{{-- Receita perdida: faltas e cancelamentos (ReceitaPerdidaService) --}}
@php
    $rp = $perdida;
    $rpGrupos = [
        'faltas' => ['label' => 'Faltas', 'metrica' => 'faltas', 'color' => 'var(--danger-color, #dc3545)'],
        'fora_prazo' => ['label' => 'Canceladas fora do prazo', 'metrica' => 'canceladas_fora_prazo', 'color' => 'var(--warning-color, #f59f00)'],
        'com_aviso' => ['label' => 'Canceladas com aviso', 'metrica' => 'canceladas_com_aviso', 'color' => '#fcd34d'],
        'sem_info' => ['label' => 'Canceladas (sem registo do prazo)', 'metrica' => 'canceladas_sem_info', 'color' => '#fde68a'],
    ];
    $rpMax = max(1, ...array_values(array_map(fn ($g) => $g['perdido'], $rp['grupos'])));
    $rpDd = fn (string $metrica, string $title) => 'data-dd-metrica="'.e($metrica).'" data-dd-desde="'.e($period['start']->toDateString()).'" data-dd-ate="'.e($period['end']->toDateString()).'" data-dd-title="'.e($title.' · '.$period['label']).'"';
@endphp
<div class="card mb-4 rp-card">
    <div class="card-header">
        <div>
            <h5 class="card-title mb-0">Receita perdida</h5>
            <div class="small text-muted">Faltas e cancelamentos · {{ $period['label'] }}</div>
        </div>
    </div>
    <div class="card-body">
        @if ($rp['qtd'] === 0)
            <div class="dm-empty">Sem faltas nem cancelamentos neste período.</div>
        @else
            <div class="rp-grid">
                <div class="rp-head">
                    <div class="rp-value">
                        {{ $eur($rp['total']) }}
                        @if ($rp['variacao'] !== null)
                            <span class="dm-trend {{ $rp['variacao'] > 0 ? 'up' : ($rp['variacao'] < 0 ? 'down' : '') }} bad" title="vs {{ $fin['comparacao'] }}">{{ $rp['variacao'] > 0 ? '+' : '' }}{{ number_format($rp['variacao'], 1, ',', ' ') }}%</span>
                        @endif
                    </div>
                    <div class="rp-sub">
                        @if ($rp['pct_marcado'] !== null){{ number_format($rp['pct_marcado'], 1, ',', ' ') }}% do valor marcado · @endif
                        {{ $num($rp['qtd']) }} {{ $rp['qtd'] === 1 ? 'marcação' : 'marcações' }}
                    </div>
                    @if ($rp['retido'] > 0)
                        <div class="rp-sub">{{ $eur($rp['retido'], 2) }} de sinais ficaram na loja (já descontados)</div>
                    @endif
                </div>
                <div class="df-bars rp-bars">
                    @foreach ($rpGrupos as $key => $g)
                        @php $row = $rp['grupos'][$key]; @endphp
                        @continue($key === 'sem_info' && $row['qtd'] === 0)
                        {{-- A linha toda (nome, número, barra e valor) abre a lista no offcanvas --}}
                        <div class="df-bar-row {{ $row['qtd'] > 0 ? 'rp-row--link' : '' }}"
                            @if ($row['qtd'] > 0)
                                role="button" tabindex="0" aria-label="Ver {{ mb_strtolower($g['label']) }} ({{ $row['qtd'] }})"
                                {!! $rpDd($g['metrica'], $g['label']) !!}
                            @endif>
                            <div class="top">
                                <span>
                                    {{ $g['label'] }}
                                    <span class="muted">· {{ $num($row['qtd']) }}</span>
                                </span>
                                <strong>{{ $eur($row['perdido']) }}</strong>
                            </div>
                            <div class="bar"><span style="width: {{ $row['perdido'] > 0 ? max(2, round($row['perdido'] / $rpMax * 100)) : 0 }}%; background: {{ $g['color'] }}"></span></div>
                        </div>
                    @endforeach
                    <div class="rp-note">Nas canceladas com aviso o sinal passa a crédito do cliente e a vaga pode ser reocupada.</div>
                </div>
            </div>
        @endif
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
        <div id="dfReceitaChart" class="dd-chart" style="min-height: 320px;"></div>
        <div class="dm-kpi-sub mt-1">Barras: faturado das marcações concluídas (verde), pré-pagamentos das que ainda não aconteceram (azul) e o que falta faturar (amarelo). Linha: faturado no período anterior.</div>
    </div>
</div>

{{-- Métodos, categorias, pendentes --}}
@php $pend = $fin['pendentes']; @endphp
<div class="dm-grid-3" style="align-items: start;">
    <div class="card mb-0">
        <div class="card-header"><h5 class="card-title mb-0">Métodos de pagamento</h5></div>
        <div class="card-body">
            @if (count($fin['metodos']) > 0)
                <div id="dfMetodosChart" class="{{ auth()->user()?->canAccessRoute('relatorios.vendas') ? 'dd-chart' : '' }}"></div>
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
                {{-- "Por receber" abre a lista das marcações já feitas com valor em falta --}}
                <div @if ($pend['passadas_qtd'] > 0) class="dd-clickable df-pend-link" role="button" tabindex="0" {!! \App\Services\Dashboard\DashboardDrilldownService::attrs('por_receber', $period['start'], $period['end'], 'Por receber · '.$period['label']) !!} @endif>
                    <div class="value">{{ $eur($pend['passadas_valor'], 2) }}</div>
                    <div class="label">Por receber de {{ $num($pend['passadas_qtd']) }} {{ $pend['passadas_qtd'] === 1 ? 'marcação já feita' : 'marcações já feitas' }}</div>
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
@include('dashboard.partials.drilldown-offcanvas')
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
    // Gráficos clicáveis: "Faturado" e métodos de pagamento → relatório de vendas filtrado (mesmo critério:
    // vendas pagas de marcações concluídas, pela data da marcação); "Por faturar" → lista no offcanvas.
    var vendasUrl = @json(auth()->user()?->canAccessRoute('relatorios.vendas') ? route('relatorios.vendas') : null);
    var abrirVendas = function (params) {
        if (!vendasUrl) return;
        window.location.href = vendasUrl + '?' + new URLSearchParams(params).toString();
    };
    var fmtDay = function (d) { return d.split('-').reverse().join('/'); };
    var el = document.querySelector('#dfReceitaChart');
    if (el && window.ApexCharts) {
        var receitaEvents = typeof window.dashDrillChartEvents === 'function' ? window.dashDrillChartEvents(function (s, i) {
            var r = series.ranges[i];
            if (!r) return;
            if (s === 0 && series.faturado[i] > 0) {
                abrirVendas({ vendas_desde: r[0], vendas_ate: r[1] });
            } else if (s === 2 && series.por_faturar[i] > 0) {
                window.dashDrillOpen({ metrica: 'por_faturar', desde: r[0], ate: r[1] },
                    'Por faturar · ' + (r[0] === r[1] ? fmtDay(r[0]) : fmtDay(r[0]) + ' – ' + fmtDay(r[1])));
            }
        }) : {};
        new ApexCharts(el, {
            series: [
                { name: 'Faturado', type: 'column', data: series.faturado },
                { name: 'Pré-pagamento', type: 'column', data: series.pre_pagamento },
                { name: 'Por faturar', type: 'column', data: series.por_faturar },
                { name: @json($period['prev_short']), type: 'line', data: series.anterior }
            ],
            chart: { height: 320, stacked: true, fontFamily: 'inherit', toolbar: { show: false }, events: receitaEvents },
            states: { active: { filter: { type: 'none' } } },
            // Barra empilhada: só o topo arredondado (sem cantos em cada parte).
            plotOptions: { bar: { borderRadius: 4, borderRadiusApplication: 'end', borderRadiusWhenStacked: 'last', columnWidth: series.categories.length > 40 ? '80%' : '55%' } },
            // Verde = faturado (concluídas), azul = pré-pagamentos, amarelo = por faturar.
            colors: [color('--success-color', '#10b981'), '#3b82f6', color('--warning-color', '#f59e0b'), muted],
            fill: { opacity: [1, 1, 0.45, 1] },
            stroke: { width: [0, 0, 0, 2], dashArray: [0, 0, 0, 5], curve: 'straight' },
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
            chart: { type: 'donut', height: 220, fontFamily: 'inherit', events: typeof window.dashDrillChartEvents === 'function' ? window.dashDrillChartEvents(function (s, i) {
                var m = metodos[i];
                if (!m) return;
                abrirVendas({ vendas_desde: @json($period['start']->toDateString()), vendas_ate: @json($period['end']->toDateString()), vendas_metodo: m.metodo !== '' ? m.metodo : @json(\App\Services\VendasReportService::METODO_SEM) });
            }) : {} },
            states: { active: { filter: { type: 'none' } } },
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
