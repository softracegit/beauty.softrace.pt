@extends('partials.layouts.main')
@section('title', 'Dashboard - Resumo | Beauty CRM')
@section('css')
@include('dashboard.partials.dm-styles')
<style>
.dash-resumo-year-toggles {
    display: flex;
    flex-wrap: wrap;
    gap: 0.5rem;
}
.dash-resumo-year-toggle {
    display: inline-flex;
    align-items: center;
    gap: 0.4rem;
    padding: 0.35rem 0.75rem;
    border: 1px solid var(--border-color);
    border-radius: var(--radius-md);
    background: transparent;
    color: var(--default-color);
    font-size: 0.8125rem;
    line-height: 1.4;
    cursor: pointer;
    transition: opacity 0.15s ease, border-color 0.15s ease;
}
.dash-resumo-year-toggle:hover {
    border-color: color-mix(in srgb, var(--accent-color), var(--border-color) 60%);
    background: transparent;
    color: var(--default-color);
}
.dash-resumo-year-toggle:not(.active) {
    opacity: 0.45;
}
.dash-resumo-year-toggle.active {
    opacity: 1;
    background: transparent;
    color: var(--default-color);
}
.dash-resumo-year-swatch {
    width: 0.75rem;
    height: 0.75rem;
    border-radius: 0.2rem;
    flex-shrink: 0;
}
#resumoTelemovelChart .apexcharts-datalabel-value,
#resumoEmailChart .apexcharts-datalabel-value,
#resumoAniversarioChart .apexcharts-datalabel-value {
    font-size: 1.5rem !important;
    font-weight: 700 !important;
    fill: var(--heading-color) !important;
}
#resumoPeriodTabs,
#resumoChartTabs {
    border-bottom: 1px solid var(--border-color);
}
#resumoPeriodTabs .nav-link,
#resumoChartTabs .nav-link {
    position: relative;
    border: none !important;
    margin-bottom: 0;
    padding-bottom: calc(0.625rem + 4px);
    font-weight: 500;
    background: transparent !important;
}
#resumoPeriodTabs .nav-link::after,
#resumoChartTabs .nav-link::after {
    content: '';
    position: absolute;
    left: 0.75rem;
    right: 0.75rem;
    bottom: -1px;
    height: 0;
    background: var(--accent-color);
    border-radius: 3px 3px 0 0;
    transition: height 0.15s ease, opacity 0.15s ease;
    z-index: 2;
}
#resumoPeriodTabs .nav-link:hover::after,
#resumoPeriodTabs .nav-link:focus::after,
#resumoChartTabs .nav-link:hover::after,
#resumoChartTabs .nav-link:focus::after {
    height: 2px;
    opacity: 0.45;
}
#resumoPeriodTabs .nav-link.active,
#resumoChartTabs .nav-link.active {
    color: var(--accent-color);
    font-weight: 600;
}
#resumoPeriodTabs .nav-link.active::after,
#resumoChartTabs .nav-link.active::after {
    height: 4px;
    opacity: 1;
}
.resumo-chart-tab-toolbar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: center;
    gap: 0.75rem;
    margin-bottom: 1rem;
}
@media (max-width: 767.98px) {
    #resumoChartTabContent .chart-container-lg {
        margin-left: -0.75rem;
        margin-right: -0.75rem;
    }
}
.dash-resumo-kpi-row {
    margin-bottom: var(--spacing-xl);
}
.dash-resumo-kpi-row > [class*="col-"] {
    display: flex;
}
.dash-resumo-kpi-row .dash-kpi {
    width: 100%;
}
.dash-resumo-vendas-card .dash-kpi-body {
    flex: 1;
    min-width: 0;
}
.dash-kpi-euro {
    font-size: 1.35rem;
    font-weight: 700;
    line-height: 1;
}
.dash-resumo-vendas-agregado {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 0.75rem;
    width: 100%;
}
.dash-resumo-vendas-metric {
    min-width: 0;
    padding: 0 0.5rem;
}
.dash-resumo-vendas-metric:first-child { padding-left: 0; }
.dash-resumo-vendas-metric:not(:first-child) {
    border-left: 1px solid var(--border-color);
    padding-left: 1rem;
}
.dash-resumo-vendas-metric-value {
    font-size: 1.25rem;
    font-weight: 700;
    color: var(--heading-color);
    line-height: 1.2;
    white-space: nowrap;
}
.dash-resumo-vendas-metric-label {
    font-size: 0.6875rem;
    color: var(--muted-color, var(--default-color));
    margin-top: 0.2rem;
    line-height: 1.3;
}
.dash-resumo-vendas-metric-label .dot {
    display: inline-block;
    width: 8px;
    height: 8px;
    border-radius: 50%;
    margin-right: 0.3rem;
    vertical-align: 0.05em;
}
/* Barra recebido (concluídas + pré-pagamentos) / por receber — mesmas cores do Financeiro */
.dash-resumo-vendas-bar {
    display: flex;
    height: 6px;
    margin-top: 0.85rem;
    border-radius: 999px;
    overflow: hidden;
    background: color-mix(in srgb, var(--default-color), transparent 92%);
}
.dash-resumo-vendas-bar span { display: block; height: 100%; }
.dash-resumo-vendas-legend {
    display: flex;
    flex-wrap: wrap;
    gap: 0.25rem 0.9rem;
    margin-top: 0.45rem;
    font-size: 0.6875rem;
    color: var(--muted-color, var(--default-color));
    line-height: 1.3;
}
.dash-resumo-vendas-legend strong { color: var(--heading-color); font-weight: 600; }
.dash-resumo-vendas-legend .dot {
    display: inline-block;
    width: 8px;
    height: 8px;
    border-radius: 50%;
    margin-right: 0.3rem;
}
.dash-resumo-c-done { background: #10b981; }
.dash-resumo-c-prepay { background: #3b82f6; }
.dash-resumo-c-due { background: #f59e0b; }
.dash-resumo-vendas-bar .dash-resumo-c-due { opacity: 0.45; }
.dash-kpi-icon.muted {
    background: color-mix(in srgb, var(--default-color), transparent 92%);
    color: var(--default-color);
}
/* Telemóvel: os três valores lado a lado, mais pequenos (a barra explica o resto). */
@media (max-width: 575.98px) {
    .dash-resumo-vendas-agregado { gap: 0.5rem; }
    .dash-resumo-vendas-metric { padding: 0; }
    .dash-resumo-vendas-metric:not(:first-child) { padding-left: 0.6rem; }
    .dash-resumo-vendas-metric-value { font-size: 1.05rem; }
}
.dash-resumo-clocks {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    flex-shrink: 0;
}
.dash-resumo-clock {
    display: inline-block;
    min-width: 8ch;
    font-variant-numeric: tabular-nums;
    font-feature-settings: "tnum" 1;
    letter-spacing: 0.02em;
    text-align: left;
}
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
    'title' => 'Resumo',
    'action' => route('dashboard'),
    'formId' => 'dash-resumo-filters',
    'clientTabs' => true,
    'tabs' => ['ontem' => 'Ontem', 'hoje' => 'Hoje', 'amanha' => 'Amanhã', 'semana' => 'Semana', 'mes' => 'Mês', 'ano' => 'Ano'],
])

@php
    use App\Models\CalendarEvent;
    use App\Support\CrmPrivacyLock;
    use App\Support\MarcacoesReportEstadoFilter;

    $periodTabs = [
        'ontem' => 'Ontem',
        'hoje' => 'Hoje',
        'amanha' => 'Amanhã',
        'semana' => 'Esta semana',
        'mes' => 'Este mês',
        'ano' => 'Este ano',
    ];
    if (! empty($intervaloLabel)) {
        $periodTabs['intervalo'] = $intervaloLabel;
    }
    // Só existem painéis para os períodos calculados (o "Ano" só quando escolhido).
    $periodTabs = array_intersect_key($periodTabs, $kpiPorPeriodo ?? []);
    $activePeriod = $activePeriod ?? 'hoje';

    $privacyLocked = app()->bound(CrmPrivacyLock::class) && app(CrmPrivacyLock::class)->isActive();
    $canLinkMarcacoesReport = ! $privacyLocked
        && (bool) (auth()->user()?->canAccessRoute('relatorios.marcacoes'));
    $reportDateWeekStart = $reportDateWeekStart ?? now()->toDateString();
    $reportDateWeekEnd = $reportDateWeekEnd ?? $reportDateWeekStart;
    $reportDateMonthStart = $reportDateMonthStart ?? now()->toDateString();
    $reportDateMonthEnd = $reportDateMonthEnd ?? $reportDateMonthStart;
    $marcacoesReportUrl = static function (string $desde, string $ate, string $estado): string {
        return route('relatorios.marcacoes', [
            'marcacoes_desde' => $desde,
            'marcacoes_ate' => $ate,
            'marcacoes_estado' => $estado,
        ]);
    };
    // Números clicáveis: abrem o offcanvas com a lista (dashboard.partials.drilldown-offcanvas).
    $canDrill = ! $privacyLocked && (bool) (auth()->user()?->canAccessRoute('dashboard.detalhe.marcacoes'));
    $drill = static fn (string $metrica, string $desde, string $ate, string $title) => $canDrill
        ? ['metrica' => $metrica, 'desde' => $desde, 'ate' => $ate, 'title' => $title]
        : null;
    $ocupacaoDashHref = auth()->user()?->canAccessRoute('dashboard.ocupacao')
        ? route('dashboard.ocupacao')
        : null;
@endphp

<div class="tab-content mb-4" id="resumoPeriodTabContent">
    @foreach($periodTabs as $periodKey => $periodLabel)
        @php
            $isActive = $periodKey === $activePeriod;
            $kpi = $kpiPorPeriodo[$periodKey] ?? ['vendas_previsto' => 0, 'vendas_feitas' => 0, 'vendas_pre_pagamento' => 0, 'vendas_por_fazer' => 0, 'clientes_atendidos' => 0, 'taxa_ocupacao' => 0, 'ocupacao_label' => 'Ocupação'];
            $ops = $opsPorPeriodo[$periodKey] ?? ['total' => 0, 'concluidas' => 0, 'faltas' => 0, 'canceladas' => 0, 'desde' => now()->toDateString(), 'ate' => now()->toDateString()];
            $opsDesde = $ops['desde'] ?? now()->toDateString();
            $opsAte = $ops['ate'] ?? $opsDesde;
        @endphp
        <div
            class="tab-pane fade {{ $isActive ? 'show active' : '' }}"
            id="resumo-pane-{{ $periodKey }}"
            role="tabpanel"
            aria-labelledby="resumo-tab-{{ $periodKey }}"
        >
            <div class="row g-3 dash-resumo-kpi-row">
                <div class="col-lg-6">
                    <div class="dash-kpi dash-resumo-vendas-card h-100">
                        <div class="dash-kpi-body">
                            <div class="dash-resumo-vendas-agregado">
                                <div class="dash-resumo-vendas-metric">
                                    <div class="dash-resumo-vendas-metric-value">{{ number_format($kpi['vendas_previsto'], 0, ',', '.') }} €</div>
                                    <div class="dash-resumo-vendas-metric-label">Total previsto</div>
                                </div>
                                <div class="dash-resumo-vendas-metric">
                                    <div class="dash-resumo-vendas-metric-value">{{ number_format($kpi['vendas_feitas'], 0, ',', '.') }} €</div>
                                    <div class="dash-resumo-vendas-metric-label"><span class="dot dash-resumo-c-done" aria-hidden="true"></span>Recebido</div>
                                </div>
                                <div class="dash-resumo-vendas-metric">
                                    <div class="dash-resumo-vendas-metric-value">{{ number_format($kpi['vendas_por_fazer'], 0, ',', '.') }} €</div>
                                    <div class="dash-resumo-vendas-metric-label"><span class="dot dash-resumo-c-due" aria-hidden="true"></span>Por receber</div>
                                </div>
                            </div>
                            @php
                                $vPre = max(0.0, (float) ($kpi['vendas_pre_pagamento'] ?? 0));
                                $vDone = max(0.0, (float) $kpi['vendas_feitas'] - $vPre);
                                $vDue = max(0.0, (float) $kpi['vendas_por_fazer']);
                                $vBase = max((float) $kpi['vendas_previsto'], $vDone + $vPre + $vDue);
                                $vPct = fn (float $v) => $vBase > 0 ? round($v / $vBase * 100, 2) : 0;
                            @endphp
                            @if ($vBase > 0)
                                <div class="dash-resumo-vendas-bar" role="img" aria-label="Recebido {{ number_format($kpi['vendas_feitas'], 0, ',', '.') }} € de {{ number_format($kpi['vendas_previsto'], 0, ',', '.') }} € previstos">
                                    <span class="dash-resumo-c-done" style="width: {{ $vPct($vDone) }}%"></span>
                                    <span class="dash-resumo-c-prepay" style="width: {{ $vPct($vPre) }}%"></span>
                                    <span class="dash-resumo-c-due" style="width: {{ $vPct($vDue) }}%"></span>
                                </div>
                                @if ($vPre > 0.009)
                                    {{-- O recebido divide-se em marcações feitas e pré-pagamentos das que ainda não aconteceram. --}}
                                    <div class="dash-resumo-vendas-legend">
                                        <span><span class="dot dash-resumo-c-done" aria-hidden="true"></span>Marcações feitas <strong>{{ number_format($vDone, 0, ',', '.') }} €</strong></span>
                                        <span><span class="dot dash-resumo-c-prepay" aria-hidden="true"></span>Pré-pagamentos <strong>{{ number_format($vPre, 0, ',', '.') }} €</strong></span>
                                    </div>
                                @endif
                            @endif
                        </div>
                    </div>
                </div>

                <div class="col-lg-3 col-sm-6">
                    {{-- Conta marcações já passadas e não canceladas (regra de resumoKpiPorPeriodo) --}}
                    <div class="dash-kpi h-100"
                        @if ($canDrill && (int) $kpi['clientes_atendidos'] > 0)
                            role="button" tabindex="0" aria-label="Ver lista: Clientes atendidos"
                            {!! \App\Services\Dashboard\DashboardDrilldownService::attrs('resumo_atendidos', \Carbon\Carbon::parse($opsDesde), \Carbon\Carbon::parse($opsAte), 'Clientes atendidos · '.$periodLabel) !!}
                        @endif>
                        <div class="dash-kpi-icon success">
                            <i class="ph-duotone ph-user-check"></i>
                        </div>
                        <div class="dash-kpi-body">
                            <div class="dash-kpi-value">{{ $kpi['clientes_atendidos'] }}</div>
                            <div class="dash-kpi-label">Clientes atendidos</div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-3 col-sm-6">
                    @if ($ocupacaoDashHref)
                        <a href="{{ $ocupacaoDashHref }}" class="dash-kpi dash-kpi--link h-100" aria-label="Abrir dashboard de ocupação">
                            <div class="dash-kpi-icon muted">
                                <i class="ph-duotone ph-chart-pie-slice"></i>
                            </div>
                            <div class="dash-kpi-body">
                                <div class="dash-kpi-value">{{ number_format($kpi['taxa_ocupacao'], 1, ',', '.') }}%</div>
                                <div class="dash-kpi-label">{{ $kpi['ocupacao_label'] ?? 'Ocupação' }}</div>
                            </div>
                        </a>
                    @else
                        <div class="dash-kpi h-100">
                            <div class="dash-kpi-icon muted">
                                <i class="ph-duotone ph-chart-pie-slice"></i>
                            </div>
                            <div class="dash-kpi-body">
                                <div class="dash-kpi-value">{{ number_format($kpi['taxa_ocupacao'], 1, ',', '.') }}%</div>
                                <div class="dash-kpi-label">{{ $kpi['ocupacao_label'] ?? 'Ocupação' }}</div>
                            </div>
                        </div>
                    @endif
                </div>
            </div>

            <div class="dash-kpi-strip mt-3 mb-0">
                @include('dashboard.partials.ops-kpi-card', [
                    'href' => $canLinkMarcacoesReport ? $marcacoesReportUrl($opsDesde, $opsAte, MarcacoesReportEstadoFilter::TUDO) : null,
                    'iconClass' => 'primary',
                    'icon' => 'ph-duotone ph-calendar-dot',
                    'value' => $ops['total'] ?? 0,
                    'label' => 'Total marcações',
                    'drill' => $drill('marcacoes_todas', $opsDesde, $opsAte, 'Total marcações · '.$periodLabel),
                ])
                @include('dashboard.partials.ops-kpi-card', [
                    'href' => $canLinkMarcacoesReport ? $marcacoesReportUrl($opsDesde, $opsAte, CalendarEvent::STATUS_TERMINADO) : null,
                    'iconClass' => 'success',
                    'icon' => 'ph-duotone ph-check-circle',
                    'value' => $ops['concluidas'] ?? 0,
                    'label' => 'Já concluídas',
                    'drill' => $drill('concluidas', $opsDesde, $opsAte, 'Já concluídas · '.$periodLabel),
                ])
                @include('dashboard.partials.ops-kpi-card', [
                    'href' => $canLinkMarcacoesReport ? $marcacoesReportUrl($opsDesde, $opsAte, CalendarEvent::STATUS_FALTOU) : null,
                    'iconClass' => 'danger',
                    'icon' => 'ph-duotone ph-user-minus',
                    'value' => $ops['faltas'] ?? 0,
                    'label' => 'Faltas',
                    'drill' => $drill('faltas', $opsDesde, $opsAte, 'Faltas · '.$periodLabel),
                ])
                @include('dashboard.partials.ops-kpi-card', [
                    'href' => $canLinkMarcacoesReport ? $marcacoesReportUrl($opsDesde, $opsAte, CalendarEvent::STATUS_CANCELADO) : null,
                    'iconClass' => 'warning',
                    'icon' => 'ph-duotone ph-x-circle',
                    'value' => $ops['canceladas'] ?? 0,
                    'label' => 'Canceladas',
                    'drill' => $drill('canceladas', $opsDesde, $opsAte, 'Canceladas · '.$periodLabel),
                ])
            </div>
        </div>
    @endforeach
</div>

<div class="dash-resumo-ops-section-title text-muted small fw-semibold text-uppercase mb-2 mt-5" style="letter-spacing: 0.04em;">Semana / Mês</div>
<div class="dash-kpi-strip mb-4">
    @include('dashboard.partials.ops-kpi-card', [
        'href' => $canLinkMarcacoesReport ? $marcacoesReportUrl($reportDateWeekStart, $reportDateWeekEnd, MarcacoesReportEstadoFilter::ATIVAS) : null,
        'iconClass' => 'primary',
        'icon' => 'ph-duotone ph-calendar-blank',
        'value' => $marcacoesEstaSemana ?? 0,
        'label' => 'Marcações esta semana',
        'drill' => $drill('ativas', $reportDateWeekStart, $reportDateWeekEnd, 'Marcações esta semana'),
    ])
    @include('dashboard.partials.ops-kpi-card', [
        'href' => $canLinkMarcacoesReport ? $marcacoesReportUrl($reportDateWeekStart, $reportDateWeekEnd, CalendarEvent::STATUS_FALTOU) : null,
        'iconClass' => 'danger',
        'icon' => 'ph-duotone ph-user-minus',
        'value' => $faltasEstaSemana ?? 0,
        'label' => 'Faltas esta semana',
        'drill' => $drill('faltas', $reportDateWeekStart, $reportDateWeekEnd, 'Faltas esta semana'),
    ])
    @include('dashboard.partials.ops-kpi-card', [
        'href' => $canLinkMarcacoesReport ? $marcacoesReportUrl($reportDateMonthStart, $reportDateMonthEnd, MarcacoesReportEstadoFilter::ATIVAS) : null,
        'iconClass' => 'success',
        'icon' => 'ph-duotone ph-calendar-check',
        'value' => $marcacoesEsteMes ?? 0,
        'label' => 'Marcações este mês',
        'drill' => $drill('ativas', $reportDateMonthStart, $reportDateMonthEnd, 'Marcações este mês'),
    ])
    @include('dashboard.partials.ops-kpi-card', [
        'href' => $canLinkMarcacoesReport ? $marcacoesReportUrl($reportDateMonthStart, $reportDateMonthEnd, CalendarEvent::STATUS_FALTOU) : null,
        'iconClass' => 'danger',
        'icon' => 'ph-duotone ph-prohibit',
        'value' => $faltasEsteMes ?? 0,
        'label' => 'Faltas este mês',
        'drill' => $drill('faltas', $reportDateMonthStart, $reportDateMonthEnd, 'Faltas este mês'),
    ])
</div>

@php
    $chartTabs = [
        'vendas-ano' => 'Vendas este ano',
        'vendas-mes' => 'Vendas este mês',
        'atendidos' => 'Clientes atendidos',
    ];
    $vendasMesLabels = $vendasMesCorrente['labels'] ?? [];
    $vendasMesData = $vendasMesCorrente['data'] ?? [];
    // Gráficos de vendas clicáveis → relatório de vendas desse mês / dia (mesmo critério: vendas pagas de marcações concluídas).
    $canVendas = ! $privacyLocked && (bool) (auth()->user()?->canAccessRoute('relatorios.vendas'));
    $vendasMesLabel = $vendasMesCorrente['month_label'] ?? '';
@endphp

<div class="card mb-4">
    <div class="card-body pb-4 pt-3">
        <ul class="nav nav-tabs nav-tabs-bordered mb-0" id="resumoChartTabs" role="tablist">
            @foreach($chartTabs as $chartKey => $chartLabel)
                <li class="nav-item" role="presentation">
                    <button
                        class="nav-link {{ $loop->first ? 'active' : '' }}"
                        id="resumo-chart-tab-{{ $chartKey }}"
                        data-bs-toggle="tab"
                        data-bs-target="#resumo-chart-pane-{{ $chartKey }}"
                        type="button"
                        role="tab"
                        aria-controls="resumo-chart-pane-{{ $chartKey }}"
                        aria-selected="{{ $loop->first ? 'true' : 'false' }}"
                    >{{ $chartLabel }}</button>
                </li>
            @endforeach
        </ul>

        <div class="tab-content pt-4" id="resumoChartTabContent">
            <div
                class="tab-pane fade show active"
                id="resumo-chart-pane-vendas-ano"
                role="tabpanel"
                aria-labelledby="resumo-chart-tab-vendas-ano"
            >
                <div class="resumo-chart-tab-toolbar">
                    <div class="dash-resumo-year-toggles" role="group" aria-label="Anos no gráfico de vendas anuais" data-chart-target="resumoVendasAnoChart">
                        <button type="button" class="dash-resumo-year-toggle active" data-series="{{ $previousYear }}">
                            <span class="dash-resumo-year-swatch" style="background-color: #d4d4d8;"></span>{{ $previousYear }}
                        </button>
                        <button type="button" class="dash-resumo-year-toggle active" data-series="{{ $currentYear }}">
                            <span class="dash-resumo-year-swatch" style="background-color: var(--accent-color);"></span>{{ $currentYear }}
                        </button>
                    </div>
                </div>
                <div class="chart-container chart-container-lg{{ $canVendas ? ' dd-chart' : '' }}" id="resumoVendasAnoChart"></div>
            </div>

            <div
                class="tab-pane fade"
                id="resumo-chart-pane-vendas-mes"
                role="tabpanel"
                aria-labelledby="resumo-chart-tab-vendas-mes"
            >
                <div class="resumo-chart-tab-toolbar">
                    <span class="text-muted small">{{ $vendasMesLabel }}</span>
                </div>
                <div class="chart-container chart-container-lg{{ $canVendas ? ' dd-chart' : '' }}" id="resumoVendasMesChart"></div>
            </div>

            <div
                class="tab-pane fade"
                id="resumo-chart-pane-atendidos"
                role="tabpanel"
                aria-labelledby="resumo-chart-tab-atendidos"
            >
                <div class="resumo-chart-tab-toolbar">
                    <div class="dash-resumo-year-toggles" role="group" aria-label="Anos no gráfico de clientes atendidos" data-chart-target="resumoAtendidosChart">
                        <button type="button" class="dash-resumo-year-toggle active" data-series="{{ $previousYear }}">
                            <span class="dash-resumo-year-swatch" style="background-color: #d4d4d8;"></span>{{ $previousYear }}
                        </button>
                        <button type="button" class="dash-resumo-year-toggle active" data-series="{{ $currentYear }}">
                            <span class="dash-resumo-year-swatch" style="background-color: var(--accent-color);"></span>{{ $currentYear }}
                        </button>
                    </div>
                </div>
                <div class="chart-container chart-container-lg{{ $canDrill ? ' dd-chart' : '' }}" id="resumoAtendidosChart"></div>
            </div>
        </div>
    </div>
</div>

@php
    $totalClientes = (int) ($clientesContacto['total'] ?? 0);
    $pctTelemovel = $totalClientes > 0 ? round((($clientesContacto['com_telemovel'] ?? 0) / $totalClientes) * 100, 1) : 0;
    $pctEmail = $totalClientes > 0 ? round((($clientesContacto['com_email'] ?? 0) / $totalClientes) * 100, 1) : 0;
    $pctAniversario = $totalClientes > 0 ? round((($clientesContacto['com_aniversario'] ?? 0) / $totalClientes) * 100, 1) : 0;
@endphp

<div class="row g-4 mb-4">
    <div class="col-lg-4">
        <div class="card h-100">
            <div class="card-header">
                <h5 class="card-title">Clientes com telemóvel preenchido</h5>
            </div>
            <div class="card-body">
                <div class="chart-container{{ $canDrill ? ' dd-chart' : '' }}" id="resumoTelemovelChart"></div>
                <div class="text-center mt-2">
                    <strong>{{ $clientesContacto['com_telemovel'] ?? 0 }}</strong>
                    <span class="text-muted">de {{ $clientesContacto['total'] ?? 0 }}</span>
                    @php $emFalta = (int) ($clientesContacto['total'] ?? 0) - (int) ($clientesContacto['com_telemovel'] ?? 0); @endphp
                    @if ($canDrill && $emFalta > 0)
                        <div class="mt-1">
                            <button type="button" class="dd-sublink small text-muted" {!! \App\Services\Dashboard\DashboardDrilldownService::attrs('sem_telemovel', now(), now(), 'Clientes sem telemóvel') !!}> Ver {{ number_format($emFalta, 0, ',', ' ') }} sem telemóvel</button>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card h-100">
            <div class="card-header">
                <h5 class="card-title">Clientes com email preenchido</h5>
            </div>
            <div class="card-body">
                <div class="chart-container{{ $canDrill ? ' dd-chart' : '' }}" id="resumoEmailChart"></div>
                <div class="text-center mt-2">
                    <strong>{{ $clientesContacto['com_email'] ?? 0 }}</strong>
                    <span class="text-muted">de {{ $clientesContacto['total'] ?? 0 }}</span>
                    @php $emFalta = (int) ($clientesContacto['total'] ?? 0) - (int) ($clientesContacto['com_email'] ?? 0); @endphp
                    @if ($canDrill && $emFalta > 0)
                        <div class="mt-1">
                            <button type="button" class="dd-sublink small text-muted" {!! \App\Services\Dashboard\DashboardDrilldownService::attrs('sem_email', now(), now(), 'Clientes sem email') !!}> Ver {{ number_format($emFalta, 0, ',', ' ') }} sem email</button>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card h-100">
            <div class="card-header">
                <h5 class="card-title">Clientes com data de aniversário</h5>
            </div>
            <div class="card-body">
                <div class="chart-container{{ $canDrill ? ' dd-chart' : '' }}" id="resumoAniversarioChart"></div>
                <div class="text-center mt-2">
                    <strong>{{ $clientesContacto['com_aniversario'] ?? 0 }}</strong>
                    <span class="text-muted">de {{ $clientesContacto['total'] ?? 0 }}</span>
                    @php $emFalta = (int) ($clientesContacto['total'] ?? 0) - (int) ($clientesContacto['com_aniversario'] ?? 0); @endphp
                    @if ($canDrill && $emFalta > 0)
                        <div class="mt-1">
                            <button type="button" class="dd-sublink small text-muted" {!! \App\Services\Dashboard\DashboardDrilldownService::attrs('sem_aniversario', now(), now(), 'Clientes sem data de aniversário') !!}> Ver {{ number_format($emFalta, 0, ',', ' ') }} sem data de aniversário</button>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
</div>

@if ($canDrill)
    @include('dashboard.partials.drilldown-offcanvas')
@endif
@endsection

@section('js')
<script>
document.addEventListener('DOMContentLoaded', function() {
    // Tabs de período: trocam no browser e guardam a escolha na sessão do Resumo.
    var resumoForm = document.getElementById('dash-resumo-filters');
    if (resumoForm) {
        resumoForm.querySelectorAll('[data-dm-tab]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var key = btn.getAttribute('data-dm-tab');
                if (!document.getElementById('resumo-pane-' + key)) {
                    // Período não calculado à partida (ex.: Ano): pede ao servidor.
                    window.location.href = resumoForm.getAttribute('action') + '?periodo=' + encodeURIComponent(key);
                    return;
                }
                resumoForm.querySelectorAll('[data-dm-tab]').forEach(function (b) {
                    b.classList.toggle('active', b === btn);
                    b.setAttribute('aria-pressed', b === btn ? 'true' : 'false');
                });
                var range = resumoForm.querySelector('.dm-range');
                if (range) range.classList.remove('is-active');
                // Mudar de loja submete este formulário: tem de levar a tab que está à vista.
                var periodoInput = resumoForm.querySelector('input[type=hidden][name=periodo]');
                if (periodoInput) periodoInput.value = key;
                document.querySelectorAll('#resumoPeriodTabContent > .tab-pane').forEach(function (pane) {
                    var on = pane.id === 'resumo-pane-' + key;
                    pane.classList.toggle('show', on);
                    pane.classList.toggle('active', on);
                });
            });
        });
    }

    var accentColor = getComputedStyle(document.documentElement).getPropertyValue('--accent-color').trim() || '#6366f1';
    var infoColor = getComputedStyle(document.documentElement).getPropertyValue('--info-color').trim() || '#3b82f6';
    var successColor = getComputedStyle(document.documentElement).getPropertyValue('--success-color').trim() || '#10b981';
    var warningColor = getComputedStyle(document.documentElement).getPropertyValue('--warning-color').trim() || '#f59e0b';
    var mutedColor = getComputedStyle(document.documentElement).getPropertyValue('--muted-color').trim() || '#6b7280';
    var borderColor = getComputedStyle(document.documentElement).getPropertyValue('--border-color').trim() || '#e5e7eb';
    var yearOlderColor = '#d4d4d8';
    var yearOlderHoverColor = '#e0e0e4';
    var barChartHeight = 460;

    function olderYearBarPath(ctx, seriesIndex, dataPointIndex) {
        if (seriesIndex !== 0) {
            return null;
        }

        return ctx.w.globals.dom.baseEl.querySelector(
            '.apexcharts-bar-series .apexcharts-series[rel="1"] path.apexcharts-bar-area[j="' + dataPointIndex + '"]'
        );
    }

    function applyOlderYearBarHover(ctx, seriesIndex, dataPointIndex) {
        var path = olderYearBarPath(ctx, seriesIndex, dataPointIndex);
        if (!path) {
            return;
        }
        path.removeAttribute('filter');
        path.style.filter = 'none';
        path.setAttribute('fill', yearOlderHoverColor);
    }

    function resetOlderYearBarHover(ctx, seriesIndex, dataPointIndex) {
        var path = olderYearBarPath(ctx, seriesIndex, dataPointIndex);
        if (!path) {
            return;
        }
        path.removeAttribute('filter');
        path.style.filter = '';
        path.setAttribute('fill', yearOlderColor);
    }

    function comparativeBarChartEvents() {
        return {
            dataPointMouseEnter: function(event, ctx, config) {
                if (config.seriesIndex !== 0) {
                    return;
                }
                var snapshot = { seriesIndex: config.seriesIndex, dataPointIndex: config.dataPointIndex };
                requestAnimationFrame(function() {
                    applyOlderYearBarHover(ctx, snapshot.seriesIndex, snapshot.dataPointIndex);
                });
            },
            dataPointMouseLeave: function(event, ctx, config) {
                if (config.seriesIndex !== 0) {
                    return;
                }
                resetOlderYearBarHover(ctx, config.seriesIndex, config.dataPointIndex);
            }
        };
    }

    var monthLabels = @json($monthLabels ?? []);
    var currentYear = @json($currentYear ?? new Date().getFullYear());
    var previousYear = @json($previousYear ?? new Date().getFullYear() - 1);

    function comparativeBarOptions(series, categories, yFormatter) {
        return {
            series: series,
            chart: {
                type: 'bar',
                height: barChartHeight,
                fontFamily: 'inherit',
                toolbar: { show: false },
                events: comparativeBarChartEvents()
            },
            plotOptions: { bar: { borderRadius: 6, columnWidth: '70%' } },
            responsive: [{
                breakpoint: 768,
                options: {
                    plotOptions: { bar: { columnWidth: '92%' } },
                    grid: { padding: { top: 4, right: 0, left: 0 } },
                    xaxis: {
                        labels: { style: { fontSize: '10px' } }
                    }
                }
            }],
            colors: [yearOlderColor, accentColor],
            dataLabels: { enabled: false },
            stroke: { show: true, width: 2, colors: ['transparent'] },
            xaxis: {
                categories: categories,
                axisBorder: { show: false },
                axisTicks: { show: false },
                labels: { style: { colors: mutedColor, fontSize: '12px' } }
            },
            yaxis: {
                labels: {
                    style: { colors: mutedColor, fontSize: '12px' },
                    formatter: yFormatter || function(v) { return v.toLocaleString('pt-PT'); }
                }
            },
            grid: { borderColor: borderColor, strokeDashArray: 4, xaxis: { lines: { show: false } }, padding: { top: 4, right: 8 } },
            legend: { show: false },
            states: {
                active: { filter: { type: 'none' } },
                hover: { filter: { type: 'lighten', value: 0.04 } }
            },
            tooltip: { y: { formatter: yFormatter || function(v) { return v.toLocaleString('pt-PT'); } } }
        };
    }

    function singleBarOptions(seriesName, data, categories, yFormatter) {
        return {
            series: [{ name: seriesName, data: data }],
            chart: {
                type: 'bar',
                height: barChartHeight,
                fontFamily: 'inherit',
                toolbar: { show: false }
            },
            plotOptions: { bar: { borderRadius: 6, columnWidth: '75%' } },
            responsive: [{
                breakpoint: 768,
                options: {
                    plotOptions: { bar: { columnWidth: '88%' } },
                    grid: { padding: { top: 4, right: 0, left: 0 } },
                    xaxis: {
                        labels: {
                            style: { fontSize: '10px' },
                            rotate: -45,
                            rotateAlways: categories.length > 20
                        }
                    }
                }
            }],
            colors: [accentColor],
            dataLabels: { enabled: false },
            stroke: { show: true, width: 2, colors: ['transparent'] },
            xaxis: {
                categories: categories,
                axisBorder: { show: false },
                axisTicks: { show: false },
                labels: { style: { colors: mutedColor, fontSize: '11px' } }
            },
            yaxis: {
                labels: {
                    style: { colors: mutedColor, fontSize: '12px' },
                    formatter: yFormatter || function(v) { return v.toLocaleString('pt-PT'); }
                }
            },
            grid: { borderColor: borderColor, strokeDashArray: 4, xaxis: { lines: { show: false } }, padding: { top: 4, right: 8 } },
            legend: { show: false },
            tooltip: { y: { formatter: yFormatter || function(v) { return v.toLocaleString('pt-PT'); } } }
        };
    }

    function bindYearToggles(chart, chartElementId) {
        var toggleGroup = document.querySelector('[data-chart-target="' + chartElementId + '"]');
        if (!toggleGroup) {
            return;
        }

        toggleGroup.querySelectorAll('[data-series]').forEach(function(button) {
            button.addEventListener('click', function() {
                var seriesName = button.getAttribute('data-series');
                chart.toggleSeries(seriesName);
                button.classList.toggle('active');
            });
        });
    }

    var vendasUrl = @json($canVendas ? route('relatorios.vendas') : null);
    var abrirVendas = function (desde, ate) {
        window.location.href = vendasUrl + '?' + new URLSearchParams({ vendas_desde: desde, vendas_ate: ate }).toString();
    };
    var vendasAnoData = [@json($vendasAnoAnterior ?? []), @json($vendasAnoAtual ?? [])];
    var vendasAnoOpts = comparativeBarOptions(
        [
            { name: String(previousYear), data: vendasAnoData[0] },
            { name: String(currentYear), data: vendasAnoData[1] }
        ],
        monthLabels,
        function(v) { return v.toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 0 }) + ' €'; }
    );
    if (vendasUrl && typeof window.dashDrillChartEvents === 'function') {
        vendasAnoOpts.states = { active: { filter: { type: 'none' } } };
        vendasAnoOpts.chart.events = Object.assign({}, vendasAnoOpts.chart.events || {}, window.dashDrillChartEvents(function (s, i) {
            if ((s !== 0 && s !== 1) || !vendasAnoData[s][i]) return;
            var y = s === 0 ? previousYear : currentYear;
            var m = String(i + 1).padStart(2, '0');
            abrirVendas(y + '-' + m + '-01', y + '-' + m + '-' + String(new Date(y, i + 1, 0).getDate()).padStart(2, '0'));
        }));
    }
    var vendasAnoChart = new ApexCharts(document.querySelector('#resumoVendasAnoChart'), vendasAnoOpts);
    vendasAnoChart.render();
    bindYearToggles(vendasAnoChart, 'resumoVendasAnoChart');

    var vendasMesData = @json($vendasMesData ?? []);
    var vendasMesOpts = singleBarOptions(
        'Vendas',
        vendasMesData,
        @json($vendasMesLabels ?? []),
        function(v) { return v.toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 0 }) + ' €'; }
    );
    var vendasMesYm = @json($vendasMesCorrente['ym'] ?? null);
    if (vendasUrl && vendasMesYm && typeof window.dashDrillChartEvents === 'function') {
        vendasMesOpts.states = { active: { filter: { type: 'none' } } };
        vendasMesOpts.chart.events = window.dashDrillChartEvents(function (s, i) {
            if (!vendasMesData[i]) return;
            var dia = vendasMesYm + '-' + String(i + 1).padStart(2, '0');
            abrirVendas(dia, dia);
        });
    }
    var vendasMesChart = new ApexCharts(document.querySelector('#resumoVendasMesChart'), vendasMesOpts);
    vendasMesChart.render();

    var atendidosOpts = comparativeBarOptions(
        [
            { name: String(previousYear), data: @json($atendidosAnoAnterior ?? []) },
            { name: String(currentYear), data: @json($atendidosAnoAtual ?? []) }
        ],
        monthLabels
    );
    // Clique num mês → clientes atendidos desse mês (mesma regra do gráfico: marcações não canceladas que já passaram).
    if (@json((bool) $canDrill) && typeof window.dashDrillChartEvents === 'function') {
        var atendidosData = [@json($atendidosAnoAnterior ?? []), @json($atendidosAnoAtual ?? [])];
        atendidosOpts.states = { active: { filter: { type: 'none' } } };
        atendidosOpts.chart.events = Object.assign({}, atendidosOpts.chart.events || {}, window.dashDrillChartEvents(function (s, i) {
            if ((s !== 0 && s !== 1) || !atendidosData[s][i]) return;
            var y = s === 0 ? previousYear : currentYear;
            var m = String(i + 1).padStart(2, '0');
            var last = new Date(y, i + 1, 0).getDate();
            window.dashDrillOpen({ metrica: 'resumo_atendidos', desde: y + '-' + m + '-01', ate: y + '-' + m + '-' + String(last).padStart(2, '0') },
                'Clientes atendidos · ' + monthLabels[i] + ' ' + y);
        }));
    }
    var atendidosChart = new ApexCharts(document.querySelector('#resumoAtendidosChart'), atendidosOpts);
    atendidosChart.render();
    bindYearToggles(atendidosChart, 'resumoAtendidosChart');

    var resumoBarCharts = {
        'resumo-chart-pane-vendas-ano': vendasAnoChart,
        'resumo-chart-pane-vendas-mes': vendasMesChart,
        'resumo-chart-pane-atendidos': atendidosChart
    };
    document.querySelectorAll('#resumoChartTabs [data-bs-toggle="tab"]').forEach(function(tabEl) {
        tabEl.addEventListener('shown.bs.tab', function(event) {
            var paneId = event.target.getAttribute('data-bs-target');
            if (paneId && paneId.charAt(0) === '#') {
                paneId = paneId.slice(1);
            }
            var chart = resumoBarCharts[paneId];
            if (chart) {
                chart.updateOptions({}, false, true);
            }
        });
    });

    function contactDonutOptions(comCount, total, percent, colors) {
        var semCount = Math.max(0, total - comCount);
        var pctLabel = Number(percent).toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 1 }) + '%';
        return {
            series: [comCount, semCount],
            chart: { type: 'donut', height: 240, fontFamily: 'inherit' },
            labels: ['Com dados', 'Sem dados'],
            colors: colors,
            plotOptions: {
                pie: {
                    donut: {
                        size: '72%',
                        labels: {
                            show: true,
                            name: { show: false },
                            value: {
                                show: true,
                                fontSize: '24px',
                                fontWeight: 700
                            },
                            total: {
                                show: true,
                                showAlways: true,
                                label: '\u00A0',
                                formatter: function() { return pctLabel; }
                            }
                        }
                    }
                }
            },
            dataLabels: { enabled: false },
            legend: { show: true, position: 'bottom', labels: { colors: mutedColor } },
            stroke: { width: 3, colors: ['var(--surface-color)'] }
        };
    }

    var totalClientes = @json((int) ($clientesContacto['total'] ?? 0));
    var pctTelemovel = @json($pctTelemovel);
    var pctEmail = @json($pctEmail);
    var pctAniversario = @json($pctAniversario);

    // Clique na fatia "Sem dados" → a lista de clientes em falta (a mesma do link por baixo do gráfico).
    var ddDonut = function (opts, metrica, title) {
        if (@json((bool) $canDrill) && typeof window.dashDrillChartEvents === 'function') {
            opts.chart.events = window.dashDrillChartEvents(function (s, i) {
                if (i !== 1 || !opts.series[1]) return;
                var hoje = new Date().toISOString().slice(0, 10);
                window.dashDrillOpen({ metrica: metrica, desde: hoje, ate: hoje }, title);
            });
            opts.states = { active: { filter: { type: 'none' } } };
        }
        return opts;
    };
    new ApexCharts(document.querySelector('#resumoTelemovelChart'), ddDonut(contactDonutOptions(
        @json((int) ($clientesContacto['com_telemovel'] ?? 0)),
        totalClientes,
        pctTelemovel,
        [successColor, borderColor]
    ), 'sem_telemovel', 'Clientes sem telemóvel')).render();

    new ApexCharts(document.querySelector('#resumoEmailChart'), ddDonut(contactDonutOptions(
        @json((int) ($clientesContacto['com_email'] ?? 0)),
        totalClientes,
        pctEmail,
        [accentColor, borderColor]
    ), 'sem_email', 'Clientes sem email')).render();

    new ApexCharts(document.querySelector('#resumoAniversarioChart'), ddDonut(contactDonutOptions(
        @json((int) ($clientesContacto['com_aniversario'] ?? 0)),
        totalClientes,
        pctAniversario,
        [warningColor, borderColor]
    ), 'sem_aniversario', 'Clientes sem data de aniversário')).render();
});
</script>
@endsection
